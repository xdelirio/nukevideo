<?php

namespace App\Observers;

use App\Jobs\IssueCertificateJob;
use App\Jobs\PushEdgeConfigJob;
use App\Jobs\SyncCdnDnsJob;
use App\Models\CdnDomain;
use App\Services\CertificateService;
use App\Services\CloudflareDns;
use Illuminate\Support\Facades\Log;

class CdnDomainObserver
{
    public function __construct(
        private CloudflareDns $cloudflare,
        private CertificateService $certificates,
    ) {}

    /**
     * A new domain asks for its certificate, and its records follow once the edges have it
     * ({@see IssueCertificateJob}). Only a domain that needs none — on a plain-HTTP installation —
     * is pointed at the fleet at once.
     */
    public function created(CdnDomain $domain): void
    {
        $domain->servable() ? SyncCdnDnsJob::trigger() : $this->certificates->request($domain);
    }

    public function updated(CdnDomain $domain): void
    {
        if ($domain->wasChanged('cloudflare_proxied')) {
            SyncCdnDnsJob::trigger();
        }
    }

    /**
     * Its records go with it — ours only — and the edges stop serving it. Never in the way of the
     * delete: a record left behind in Cloudflare is a line to remove by hand, and a domain that
     * cannot be deleted because an API is down is a worse trade.
     */
    public function deleted(CdnDomain $domain): void
    {
        try {
            $this->cloudflare->remove($domain->hostname);
        } catch (\Throwable $e) {
            Log::warning('Could not remove the Cloudflare records of a CDN domain', ['hostname' => $domain->hostname, 'error' => $e->getMessage()]);
        }

        if ($domain->hasCertificate()) {
            PushEdgeConfigJob::dispatch();
        }
    }
}
