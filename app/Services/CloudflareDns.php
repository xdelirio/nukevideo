<?php

namespace App\Services;

use App\Jobs\SyncCdnDnsJob;
use App\Models\CdnDomain;
use App\Models\Node;
use App\Settings\CloudflareSettings;
use App\Support\IpAddress;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The CDN domains' DNS records in Cloudflare: under every domain, one address record per proxy
 * viewers are sent to ({@see Node::servingSet()}), so a domain resolves to the whole fleet and a
 * resolver hands each viewer one of them.
 *
 * The set is reconciled rather than appended to: a node that is deployed, drained, deleted or
 * stops answering the probe changes it, and {@see SyncCdnDnsJob} brings every domain in line —
 * creating what is missing, deleting what no longer belongs. DNS-only records carry a one-minute
 * TTL, which is how long a resolver may keep sending viewers to a node after it left the set.
 *
 * It only ever touches what it wrote. Every record it creates carries {@see COMMENT}, and a
 * record under the same name without it is somebody's: an apex that already serves a site, a
 * CNAME to another provider. Rewriting one would take that site down from a settings page, so
 * a foreign record that points anywhere but at a node of ours stops the domain with the reason.
 *
 * Everything here is optional. No token, a domain in a zone the token cannot see, a node reached
 * over a private address: each is a line saying the records are the operator's to create.
 */
class CloudflareDns
{
    private const API = 'https://api.cloudflare.com/client/v4';

    /** How a record says it is ours. Compared whole, so editing it in the dashboard disowns it. */
    public const COMMENT = 'Managed by NukeVideo';

    /** The record types that answer for a name, and so collide with the ones we want there. */
    private const ADDRESS_TYPES = ['A', 'AAAA', 'CNAME'];

    /**
     * Seconds a resolver may keep a DNS-only answer. The shortest Cloudflare allows outside an
     * enterprise plan, because it is how long viewers keep reaching a node that left the set.
     * A proxied record takes 1, Cloudflare's "automatic", the only value it accepts.
     */
    private const TTL = 60;

    public function __construct(private CloudflareSettings $settings) {}

    public function configured(): bool
    {
        return $this->settings->api_token !== '';
    }

    /**
     * Brings every domain in line with the proxies viewers should reach, and says what was done
     * in one line per domain. Empty when there is nothing to say: no token, or no domain.
     *
     * A domain that fails is a line, not an exception: one zone the token cannot write is no
     * reason to leave the others pointing at a node that is gone.
     *
     * One run at a time — the queued job and a deploy's own run alike: each reads the fleet once
     * and reconciles every domain against it, so two overlapping runs could let the one that read
     * the older fleet finish last, deleting the record of a node just deployed or restoring one
     * just drained. Waiting for the other ends with this run reading the fleet as it is.
     *
     * @return list<string>
     */
    public function syncAll(): array
    {
        try {
            return $this->exclusively(fn () => $this->reconcile());
        } catch (LockTimeoutException) {
            return ['Another DNS sync ran for over 30 seconds; the next run, within 15 minutes, brings the records in line.'];
        }
    }

    /**
     * The addresses the domains are pointed at: the serving proxies' public ones, each once —
     * two proxy nodes on one host share its address, and a duplicate record is one Cloudflare
     * refuses, stopping the whole domain. In the one spelling Cloudflare hands back, so a node
     * entered as `2001:0db8::0001` is not "moved" on every run.
     *
     * @param  Collection<int, Node>  $serving
     * @return list<string>
     */
    public static function addresses(Collection $serving): array
    {
        return $serving->filter->hasPublicAddress()
            ->map(fn (Node $node) => IpAddress::canonical($node->ip_address))
            ->unique()->values()->all();
    }

    /** One sync or removal at a time ({@see syncAll()}). */
    private function exclusively(\Closure $callback): mixed
    {
        return Cache::lock('cdn:dns', 90)->block(30, $callback);
    }

    /** @return list<string> */
    private function reconcile(): array
    {
        $domains = CdnDomain::orderBy('id')->get();

        if (! $this->configured() || $domains->isEmpty()) {
            return [];
        }

        $lines = [];
        $serving = Node::servingSet();
        $addresses = self::addresses($serving);
        // A serving proxy on a private address is the operator's to point (by its public, NAT'd
        // address): a record of theirs the sync does not recognise is then taken for that.
        $byHand = $serving->reject->hasPublicAddress();
        $pointedByHand = $byHand->isNotEmpty();
        // Asked once per run, not once per domain, and only when a domain needs it: a paginated
        // list, the same for every domain.
        $zones = null;
        // Every proxy's address, serving or not, to tell a stale hand-made record from a foreign one.
        $proxies = Node::proxy()->pluck('ip_address')->map(IpAddress::canonical(...))->all();

        foreach ($byHand as $node) {
            $lines[] = "Skipped {$node->name}: {$node->ip_address} is not a public address, so it is left for you to point the domains at.";
        }

        foreach ($domains as $domain) {
            // Not pointed at the fleet before the edges can serve it. Above all for a name carried
            // over from a release where it was one node's: it keeps resolving to that node, whose
            // edge still answers for it, until the certificate every edge needs is in.
            if (! $domain->servable()) {
                $lines[] = "{$domain->hostname}: waiting for its certificate, records left as they are.";

                continue;
            }

            try {
                $zones ??= $addresses === [] ? [] : $this->allZones();
                $lines[] = $this->syncDomain($domain, $addresses, $zones, $proxies, $pointedByHand);
            } catch (\RuntimeException $e) {
                $lines[] = "{$domain->hostname}: {$e->getMessage()}";
            }
        }

        return $lines;
    }

    /**
     * Points one domain at exactly `$addresses`. Throws when the domain's name holds a record that
     * is not ours and contradicts them.
     *
     * @param  list<string>  $addresses  canonical ({@see addresses()})
     * @param  array<int, array{id: string, name: string}>  $zones  every zone the token can see
     * @param  list<string>  $proxies  every proxy's address, serving or not
     * @param  bool  $pointedByHand  a serving proxy is on a private address, for the operator to point
     */
    private function syncDomain(CdnDomain $domain, array $addresses, array $zones, array $proxies, bool $pointedByHand): string
    {
        $hostname = $domain->hostname;

        // No proxy to point at is never a reason to empty a name: whatever the records say now is
        // the better guess, and the next node to come up fills them in.
        if ($addresses === []) {
            return "{$hostname}: no proxy to point at, records left as they are.";
        }

        $zone = self::zoneFor($hostname, $zones);

        if (! $zone) {
            return "{$hostname}: skipped, no Cloudflare zone this token can see covers it.";
        }

        // The domain's own choice when it made one, the installation's otherwise.
        $proxied = $domain->cloudflare_proxied ?? $this->settings->proxied;
        $mode = $proxied ? 'proxied' : 'DNS only';

        $records = $this->addressRecords($zone['id'], $hostname);
        $ours = array_values(array_filter($records, fn ($r) => ($r['comment'] ?? null) === self::COMMENT));
        $foreign = array_values(array_filter($records, fn ($r) => ($r['comment'] ?? null) !== self::COMMENT));

        $wanted = $addresses;
        $notes = [];

        foreach ($foreign as $record) {
            // A name with a CNAME can hold nothing else.
            if ($record['type'] === 'CNAME') {
                throw new \RuntimeException("Cloudflare already has a CNAME for it pointing at {$record['content']}, and NukeVideo did not create it. Delete it; the next sync, within 15 minutes, points the domain.");
            }

            // One of our addresses, by someone else's hand: it answers as ours would, so it is
            // left there and not doubled — and never deleted, since it is not ours to delete.
            $match = self::find($record['content'], $wanted);
            if ($match !== false) {
                unset($wanted[$match]);

                continue;
            }

            // A proxy's, by someone else's hand, that is not serving now: still not ours to delete,
            // and no reason to stop keeping the rest of the name in line.
            if (self::find($record['content'], $proxies) !== false) {
                $notes[] = "a record NukeVideo did not create still points at {$record['content']}, a proxy that is not serving: remove it by hand";

                continue;
            }

            if ($pointedByHand) {
                $notes[] = "kept a record NukeVideo did not create, pointing at {$record['content']}, taken for a proxy you point by hand";

                continue;
            }

            throw new \RuntimeException("Cloudflare already has a {$record['type']} record for it pointing at {$record['content']}, which is not a proxy of this installation, and NukeVideo did not create it. Delete it; the next sync, within 15 minutes, points the domain.");
        }

        $created = $updated = 0;
        $stale = [];

        foreach ($ours as $record) {
            $match = self::find($record['content'] ?? '', $wanted);

            if ($match === false) {
                $stale[] = $record['id'];

                continue;
            }

            $ip = $wanted[$match];
            unset($wanted[$match]);

            if ((bool) ($record['proxied'] ?? false) !== $proxied || (int) ($record['ttl'] ?? 0) !== ($proxied ? 1 : self::TTL)) {
                $this->call('put', "zones/{$zone['id']}/dns_records/{$record['id']}", $this->payload($hostname, $ip, $proxied));
                $updated++;
            }
        }

        foreach ($wanted as $ip) {
            $this->call('post', "zones/{$zone['id']}/dns_records", $this->payload($hostname, $ip, $proxied));
            $created++;
        }

        // Deleted last, so swapping the whole set — the only proxy's address edited — never leaves
        // the name with no record: a failure on the way stops with old and new both published,
        // where a resolver asking in between would otherwise cache "no such address" for as long
        // as the zone's negative TTL.
        foreach ($stale as $id) {
            $this->call('delete', "zones/{$zone['id']}/dns_records/{$id}");
        }
        $deleted = count($stale);

        $changes = $created + $updated + $deleted === 0
            ? 'already up to date'
            : implode(', ', array_filter([
                $created ? "{$created} created" : null,
                $updated ? "{$updated} updated" : null,
                $deleted ? "{$deleted} removed" : null,
            ]));

        return "{$hostname} → ".implode(', ', $addresses)." ({$mode}): {$changes}".($notes ? '; '.implode('; ', $notes) : '').'.';
    }

    /**
     * Removes every record this class created under a hostname, for a domain being deleted.
     * Returns how many. Records somebody else made under the name are left where they are.
     */
    public function remove(string $hostname): int
    {
        if (! $this->configured()) {
            return 0;
        }

        // Under the sync's lock: a run past its check that the domain still exists would otherwise
        // create records after these were listed, and none would ever remove them.
        return $this->exclusively(fn () => $this->removeRecords($hostname));
    }

    private function removeRecords(string $hostname): int
    {
        $zone = self::zoneFor($hostname, $this->allZones());

        if (! $zone) {
            return 0;
        }

        $removed = 0;
        foreach ($this->addressRecords($zone['id'], $hostname) as $record) {
            if (($record['comment'] ?? null) === self::COMMENT) {
                $this->call('delete', "zones/{$zone['id']}/dns_records/{$record['id']}");
                $removed++;
            }
        }

        return $removed;
    }

    private function payload(string $hostname, string $ip, bool $proxied): array
    {
        return [
            'type' => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 'AAAA' : 'A',
            'name' => $hostname,
            'content' => $ip,
            'ttl' => $proxied ? 1 : self::TTL,
            'proxied' => $proxied,
            'comment' => self::COMMENT,
        ];
    }

    /**
     * The names of the zones a token can see — the stored one, or one being tried before it is
     * saved. It is the cheapest call that needs exactly the permission everything else here
     * starts from, which makes it the token check as well.
     *
     * @return array<int, string>
     */
    public function zones(?string $token = null): array
    {
        return array_column($this->allZones($token), 'name');
    }

    /**
     * The zone a hostname belongs to: the longest one it ends with, so `edge.eu.example.com`
     * lands in a delegated `eu.example.com` when the token sees both.
     *
     * @param  array<int, array{id: string, name: string}>  $zones
     * @return array{id: string, name: string}|null
     */
    private static function zoneFor(string $hostname, array $zones): ?array
    {
        $match = null;

        foreach ($zones as $zone) {
            $name = strtolower($zone['name']);
            if ($hostname !== $name && ! str_ends_with($hostname, ".{$name}")) {
                continue;
            }
            if (! $match || strlen($name) > strlen($match['name'])) {
                $match = ['id' => $zone['id'], 'name' => $name];
            }
        }

        return $match;
    }

    /** @return array<int, array{id: string, name: string}> */
    private function allZones(?string $token = null): array
    {
        return $this->everyPage('zones', ['per_page' => 50], $token);
    }

    /** @return array<int, array<string, mixed>> */
    private function addressRecords(string $zoneId, string $hostname): array
    {
        // Asked for by name and filtered by name again, over every page: the answer decides
        // whether a record gets overwritten, so it does not rest on the filter having been
        // honoured — were it ignored, this reads the whole zone and is still right.
        return array_values(array_filter(
            $this->everyPage("zones/{$zoneId}/dns_records", ['name' => $hostname, 'per_page' => 100]),
            fn ($record) => in_array($record['type'] ?? null, self::ADDRESS_TYPES, true)
                && strtolower($record['name'] ?? '') === $hostname,
        ));
    }

    /** @return array<int, array<string, mixed>> every result of a paginated listing */
    private function everyPage(string $path, array $query, ?string $token = null): array
    {
        $results = [];
        $page = 1;

        do {
            $body = $this->call('get', $path, [...$query, 'page' => $page], $token);
            array_push($results, ...($body['result'] ?? []));
            $pages = (int) ($body['result_info']['total_pages'] ?? 1);
        } while ($page++ < $pages);

        return $results;
    }

    /**
     * The key of the address in `$addresses` (canonical) that a record's content names, or false.
     * Compared as addresses, not as text: Cloudflare hands an AAAA back in its shortest form. A
     * CNAME's target is no address at all and never equals one.
     *
     * @param  array<int, string>  $addresses
     */
    private static function find(string $content, array $addresses): int|false
    {
        $address = IpAddress::canonical($content);

        return $address === null ? false : array_search($address, $addresses, true);
    }

    /**
     * One request, with Cloudflare's own words in the failure: its errors name the cause (a
     * token without the permission, a record that already exists) far better than a status code.
     */
    private function call(string $method, string $path, array $data = [], ?string $token = null): array
    {
        try {
            $response = Http::baseUrl(self::API)
                ->withToken($token ?? $this->settings->api_token)
                ->acceptJson()
                ->timeout(15)
                ->{$method}($path, $data);
        } catch (ConnectionException $e) {
            throw new \RuntimeException("Cloudflare could not be reached: {$e->getMessage()}");
        }

        $body = $response->json() ?? [];

        if ($response->failed() || ! ($body['success'] ?? false)) {
            $errors = implode('; ', array_filter(array_column($body['errors'] ?? [], 'message')));

            throw new \RuntimeException('Cloudflare refused the request: '.($errors ?: "HTTP {$response->status()}"));
        }

        return $body;
    }
}
