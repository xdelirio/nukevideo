<?php

namespace App\Console\Commands;

use App\Jobs\SyncCdnDnsJob;
use App\Models\CdnDomain;
use App\Models\Node;
use App\Support\IpAddress;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Console\Command;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Keeps dead proxies out of the CDN domains' DNS.
 *
 * A proxy that stops answering is not stopped by this — its containers are the operator's to
 * manage, and nothing here can tell a crashed node from one the API host simply cannot reach.
 * It only counts silence: after {@see Node::HEALTH_FAILURE_THRESHOLD} consecutive failures the
 * node's address leaves every domain ({@see SyncCdnDnsJob}), and one good probe puts it back.
 * Resolvers keep the old answer for the records' TTL, a minute; the other edges stop sending it
 * their misses on their own, at the first refused connection.
 *
 * Each node is asked directly, at its own address, for the primary domain — as a viewer the DNS
 * sent there would ask, certificate included — rather than through the domain, which would reach
 * whichever node a resolver picked. With no domain the edges can serve yet, it is asked on port 80
 * by its address.
 *
 * Liveness is a 2xx/3xx carrying `X-NukeVideo-Edge` with the node's own id. The header is the
 * whole test: a reverse proxy with no route for the host answers 404, Cloudflare answers 403 or a
 * challenge page, an address that moved answers somebody else's site — all of which have status
 * codes and none of which is the edge. An edge from before the header existed fails the probe
 * too — redeploy it. Should the API host lose the fleet altogether, the DNS keeps every active
 * node rather than none ({@see Node::servingSet()}).
 */
class ProbeProxyNodes extends Command
{
    protected $signature = 'nodes:probe';

    protected $description = 'Probe the self-hosted proxy nodes and keep the silent ones out of the CDN domains\' DNS';

    public const HEADER = 'X-NukeVideo-Edge';

    /** Seconds a probe waits. A node that takes longer to answer a 204 is not one to send viewers to. */
    private const TIMEOUT = 5;

    public function handle(): int
    {
        $nodes = Node::proxy()->active()->get();

        if ($nodes->isEmpty()) {
            return self::SUCCESS;
        }

        // Through the primary only once the edges can serve it: before its certificate is in,
        // every edge refuses the name, and the probe would condemn the whole fleet.
        $primary = CdnDomain::primary();
        $domain = $primary?->servable() ? $primary->hostname : null;

        $responses = Http::pool(fn (Pool $pool) => $nodes->map(
            fn (Node $node) => $this->request($pool->as((string) $node->id), $node, $domain),
        )->all());

        // What the DNS points at, before and after: only a change to it needs a sync. A node that
        // stays down, or stays up, changes nothing.
        $serving = Node::servingSet()->modelKeys();

        foreach ($nodes as $node) {
            $response = $responses[(string) $node->id] ?? null;

            if ($this->isAlive($response, $node)) {
                $recovered = ! $node->isHealthy() || $node->last_healthy_at === null;
                $node->markHealthy();
                $this->line("{$node->name}: ok".($recovered ? ' (back in rotation)' : ''));

                continue;
            }

            $reason = $response instanceof Response ? "HTTP {$response->status()}" : 'unreachable';

            $node->markProbeFailed();
            $this->warn("{$node->name}: {$reason} ({$node->health_failures} consecutive)".($node->isHealthy() ? '' : ' — out of rotation'));
        }

        if (Node::servingSet()->modelKeys() !== $serving) {
            SyncCdnDnsJob::trigger();
        }

        return self::SUCCESS;
    }

    /**
     * The primary domain, resolved to this node's address instead of through DNS — so the request
     * reaches the node it is about, with the name and the certificate a viewer would get.
     */
    private function request(PendingRequest $request, Node $node, ?string $domain): PromiseInterface|Response
    {
        $request = $request->timeout(self::TIMEOUT)
            ->connectTimeout(self::TIMEOUT)
            ->withOptions(['allow_redirects' => false]);

        if (! $domain) {
            return $request->get('http://'.IpAddress::bracket($node->ip_address).'/healthz');
        }

        $scheme = Node::proxyScheme();
        $port = Node::tls() ? 443 : 80;

        return $request
            ->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$domain}:{$port}:".IpAddress::bracket($node->ip_address)]]])
            ->get("{$scheme}{$domain}/healthz");
    }

    /**
     * A failed connection arrives as an exception object in the pool result rather than as a
     * Response, which is what the instanceof check covers.
     */
    private function isAlive(mixed $response, Node $node): bool
    {
        return $response instanceof Response
            && $response->status() < 400
            && $response->header(self::HEADER) === (string) $node->id;
    }
}
