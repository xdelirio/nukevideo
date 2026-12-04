<?php

namespace App\Jobs;

use App\Models\CdnDomain;
use App\Services\CertificateService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Issues one domain's certificate, or every one that is due, and has the proxies handed them
 * ({@see CertificateService}, {@see PushEdgeConfigJob}).
 * Queued because a DNS challenge waits for its record to propagate, which is minutes rather than
 * a request's worth of time.
 */
class IssueCertificateJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // On the API host, where lego and the Cloudflare token are, but not on `default`: its
    // supervisor kills at 60 s and its connection hands a job to another worker after 90, while
    // a DNS challenge alone can wait minutes for the record to propagate. The node operations'
    // connection waits long jobs out (config/queue.php).
    public const CONNECTION = RunNodeOperationJob::CONNECTION;

    public const QUEUE = RunNodeOperationJob::QUEUE;

    // Once. A refusal is recorded on the domain for the panel to show, and the hourly renewal
    // asks again; retrying at once would only spend Let's Encrypt's limit on failed orders.
    public $tries = 1;

    public $backoff = 0;

    // Waiting for lego (CertificateService::LOCK_WAIT), then one issuance or more. Under the
    // node-ops supervisor's 1500.
    public $timeout = 1400;

    // A worker killed mid-issuance never releases the lock; without an end to it the domain
    // could never be issued again.
    public $uniqueFor = 1600;

    /**
     * One domain, or with none every domain that is due ({@see CertificateService::renewDue()}),
     * one after the other. `$force` issues the one domain whether or not it is due: an operator
     * asking for it now.
     */
    public function __construct(public ?int $domainId = null, public bool $force = false)
    {
        $this->onConnection(self::CONNECTION)->onQueue(self::QUEUE);
    }

    // One issuance per domain at a time, and one renewal run: two at once would be two orders
    // for the same name.
    public function uniqueId(): string
    {
        return $this->domainId === null ? 'due' : (string) $this->domainId;
    }

    public function handle(CertificateService $certificates): void
    {
        $domains = $this->domainId === null
            ? CdnDomain::orderBy('id')->get()
            : CdnDomain::whereKey($this->domainId)->get();   // empty when deleted while it waited

        foreach ($domains as $domain) {
            if (! $this->force && ! $certificates->due($domain)) {
                continue;
            }

            // Pushed after each one, so a run killed at its timeout with domains left — the next
            // hourly run takes them — has still handed out what it issued. Pushes queued meanwhile
            // are one ({@see PushEdgeConfigJob}). A refusal is already on the domain, for the panel
            // to show, and no reason to stop the domains after it.
            try {
                if ($certificates->issue($domain, force: $this->force)) {
                    PushEdgeConfigJob::dispatch();
                }
            } catch (\RuntimeException) {
                continue;
            }
        }
    }

    /**
     * A refusal is already on the domain ({@see CertificateService::issue()}); a job killed on
     * its way — the worker's timeout, a lost worker — is not, and would leave the panel saying
     * nothing while the certificate never comes.
     */
    public function failed(?\Throwable $e): void
    {
        $domain = CdnDomain::find($this->domainId);

        if ($domain && $e) {
            $domain->forceFill(['certificate_error' => 'The issuance did not finish: '.$e->getMessage()])->saveQuietly();
        }
    }
}
