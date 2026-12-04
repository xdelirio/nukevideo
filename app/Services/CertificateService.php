<?php

namespace App\Services;

use App\Jobs\IssueCertificateJob;
use App\Models\CdnDomain;
use App\Models\Node;
use App\Settings\CloudflareSettings;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * The CDN domains' TLS certificates, issued here and handed to every proxy
 * ({@see EdgeConfigService}) rather than requested by each proxy for itself.
 *
 * One domain resolves to the whole fleet, so a proxy asking Let's Encrypt on its own can never be
 * sure the HTTP challenge reaches it rather than a neighbour, and a DNS challenge from every proxy
 * would put a token that can rewrite the zone on every machine facing the internet. Issuing once
 * here keeps that token on the API host, which already holds every other credential, makes one
 * certificate per domain instead of one per node — Let's Encrypt allows five a week for the same
 * name — and lets a new proxy start serving the moment it is deployed.
 *
 * The ACME side is `lego` (go-acme), the binary the image carries, solving the DNS challenge
 * through the Cloudflare token in the panel's settings. Its account and working copies live in
 * {@see legoPath()}; the certificate that matters is the one stored on the domain, so losing that
 * directory costs a new ACME account at the next issuance and nothing else.
 */
class CertificateService
{
    /** Seconds one issuance may take: a DNS challenge waits for the TXT record to propagate. */
    private const TIMEOUT = 300;

    /**
     * Seconds an issuance waits for the others ahead of it: several domains added in a row are
     * issued one after the other, a minute or two each. Within IssueCertificateJob::$timeout.
     */
    public const LOCK_WAIT = 600;

    public const NO_TOKEN = 'Issuing a certificate needs a Cloudflare API token with DNS:Edit on the domain\'s zone (CDN → Cloudflare).';

    public function __construct(
        private CloudflareSettings $cloudflare,
        private CloudflareDns $dns,
    ) {}

    /**
     * Whether a domain needs a certificate now: it has none, or less than a third of its
     * lifetime left — 30 days of a 90-day certificate, and proportionally less of the shorter
     * ones Let's Encrypt is moving to, which still leaves many hourly runs to retry in.
     */
    public function due(CdnDomain $domain): bool
    {
        if (! $domain->hasCertificate() || ! $domain->certificate_expires_at) {
            return true;
        }

        $issued = openssl_x509_parse($domain->certificate)['validFrom_time_t'] ?? null;
        $expires = $domain->certificate_expires_at->getTimestamp();
        $lifetime = $issued ? $expires - $issued : 90 * 86400;

        return $expires - now()->getTimestamp() < $lifetime / 3;
    }

    /**
     * Issues the domain's certificate and stores it, or records why it could not and throws.
     * The proxies receive it from {@see IssueCertificateJob}, which pushes the edge config after.
     *
     * Unless `$force`, only while it is still due, asked once lego is free: two requests for one
     * name — a domain just added, and the hourly run finding it still without one — would
     * otherwise be two orders, each counted against the CA's weekly limit. Returns whether it
     * issued.
     */
    public function issue(CdnDomain $domain, bool $force = true): bool
    {
        if (! $this->dns->configured()) {
            $this->fail($domain, self::NO_TOKEN);
        }

        // One lego at a time, whatever the domain: they share one ACME account in one directory,
        // and two first runs at once would each register an account and save its key over the
        // other's. A wait or a run that times out is recorded like any refusal, so the domain
        // says why.
        try {
            $result = Cache::lock('cdn:lego', self::TIMEOUT + 30)->block(self::LOCK_WAIT, function () use ($domain, $force) {
                $domain->refresh();

                return $force || $this->due($domain) ? $this->runLego($domain) : null;
            });
        } catch (LockTimeoutException) {
            $this->fail($domain, 'Other certificates were being issued for over '.self::LOCK_WAIT.' seconds; the hourly renewal issues this one.');
        } catch (ProcessTimedOutException) {
            $this->fail($domain, 'lego did not finish within '.self::TIMEOUT.' seconds: the DNS challenge record may not have propagated. The hourly renewal tries again.');
        }

        if ($result === null) {
            return false;
        }

        if ($result->failed()) {
            // lego logs the CA's and Cloudflare's own words, which name the cause far better
            // than an exit code: a token without the permission, a zone it cannot see.
            $output = trim($result->errorOutput()."\n".$result->output());
            $this->fail($domain, 'lego failed: '.Str::of($output)->explode("\n")->filter()->take(-5)->implode("\n"));
        }

        $base = self::legoPath()."/certificates/{$domain->hostname}";
        $certificate = @file_get_contents("{$base}.crt");
        $key = @file_get_contents("{$base}.key");
        $parsed = $certificate ? openssl_x509_parse($certificate) : false;

        if (! $certificate || ! $key || ! $parsed) {
            $this->fail($domain, "lego reported success but left no readable certificate at {$base}.crt.");
        }

        $domain->forceFill([
            'certificate' => $certificate,
            'private_key' => $key,
            'certificate_expires_at' => now()->setTimestamp($parsed['validTo_time_t']),
            'certificate_error' => null,
        ])->save();

        return true;
    }

    private function runLego(CdnDomain $domain): ProcessResult
    {
        return Process::timeout(self::TIMEOUT)
            ->env(['CF_DNS_API_TOKEN' => $this->cloudflare->api_token])
            ->run([
                'lego', 'run',
                '--accept-tos',
                '--server', config('nuke.acme_directory'),
                '--dns', 'cloudflare',
                '--domains', $domain->hostname,
                '--cert.name', $domain->hostname,
                '--path', self::legoPath(),
                // The decision to renew is ours ({@see due()}), made against the stored
                // certificate; lego's own reading of its working copy could say otherwise.
                '--renew-force',
                // lego sleeps up to eight minutes before a renewal to spread the load on the CA;
                // a scheduled run that picked the time itself has already done the spreading.
                '--no-random-sleep',
                // No propagation check of our own: Cloudflare publishes the record in seconds, and
                // the CA reads it from its own resolvers. lego's checks query Cloudflare's
                // nameservers straight over UDP 53, then the system resolver, and a host whose
                // firewall drops the first or whose resolver still caches an earlier attempt's
                // record spent the whole timeout there and issued nothing. A record still not
                // out after the wait fails that try, and the hourly run tries again.
                '--dns.propagation.wait', '60s',
                '--log.format', 'text',
            ]);
    }

    /**
     * Queues the domain's issuance. Nothing on a plain-HTTP installation, which serves no TLS.
     * Without a token the job records why on the domain ({@see issue()}), for the panel to show.
     * `$force` for an operator asking for it now, whether or not it is due.
     */
    public function request(CdnDomain $domain, bool $force = false): void
    {
        if (Node::tls()) {
            IssueCertificateJob::dispatch($domain->id, $force);
        }
    }

    /**
     * Requests every certificate that is due and returns how many: none on a plain-HTTP
     * installation. Queued even without a token, so each due domain says why ({@see issue()}) —
     * renewals that stop silently are certificates that expire with nobody told.
     *
     * One job for all of them, issuing one after the other: lego runs one at a time anyway
     * ({@see issue()}), and jobs queued side by side would only wait on each other until the
     * later ones gave up.
     */
    public function renewDue(): int
    {
        if (! Node::tls()) {
            return 0;
        }

        $due = CdnDomain::orderBy('id')->get()->filter(fn (CdnDomain $domain) => $this->due($domain))->count();

        if ($due > 0) {
            IssueCertificateJob::dispatch();
        }

        return $due;
    }

    public static function legoPath(): string
    {
        return storage_path('app/lego');
    }

    private function fail(CdnDomain $domain, string $reason): never
    {
        $domain->forceFill(['certificate_error' => $reason])->save();

        throw new \RuntimeException($reason);
    }
}
