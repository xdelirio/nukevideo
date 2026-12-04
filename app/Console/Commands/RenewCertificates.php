<?php

namespace App\Console\Commands;

use App\Models\Node;
use App\Services\CertificateService;
use App\Services\CloudflareDns;
use Illuminate\Console\Command;

/**
 * Queues an issuance for every CDN domain whose certificate is missing or due
 * ({@see CertificateService::due()}). Hourly: a certificate is due with a third of its lifetime
 * left, so a CA or Cloudflare outage gets weeks of retries before anything expires, and a domain
 * with none waits an hour at most.
 */
class RenewCertificates extends Command
{
    protected $signature = 'cdn:certificates';

    protected $description = 'Issue or renew the CDN domains\' certificates that are missing or due';

    public function handle(CertificateService $certificates, CloudflareDns $cloudflare): int
    {
        $queued = $certificates->renewDue();

        // Said here as well as on each domain: without a token whatever was queued will fail.
        if (Node::tls() && ! $cloudflare->configured()) {
            $this->warn('No Cloudflare API token: no certificate can be issued or renewed (CDN → Cloudflare).');

            return self::FAILURE;
        }

        $this->info($queued === 0 ? 'No certificate is due.' : "Queued {$queued} certificate(s).");

        return self::SUCCESS;
    }
}
