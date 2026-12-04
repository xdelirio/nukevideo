<?php

namespace App\Jobs;

use App\Services\CloudflareDns;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Brings every CDN domain's DNS in line with the proxies viewers should reach
 * ({@see CloudflareDns::syncAll()}). Dispatched whenever that set may have changed — a domain
 * saved, a proxy deployed, drained, deleted, or crossing the probe's threshold — and every few
 * minutes by the scheduler as well, which is what repairs a run that Cloudflare refused.
 *
 * Unique until it starts rather than until it ends: a change that lands while a run is reading
 * the fleet must queue another run, not be swallowed by the one already going.
 */
class SyncCdnDnsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // The API host's queue: it holds the Cloudflare token, and nothing here is worth a worker.
    public const QUEUE = 'default';

    // Once: the scheduler runs it again within minutes, and so does the next change to the fleet.
    public $tries = 1;

    public $backoff = 0;

    // Up to 30 s waiting for a run already going (CloudflareDns::syncAll), then a few Cloudflare
    // calls per domain. Under the redis connection's 90 s retry_after, or a slow run would be
    // handed to a second worker while it still writes records.
    public $timeout = 85;

    // A job lost before it started would otherwise hold the lock, and swallow every sync after it,
    // for good; this lets the next scheduled run through.
    public $uniqueFor = 600;

    public function __construct()
    {
        $this->onQueue(self::QUEUE);
    }

    /**
     * Queues a run when there is a token to run with; nothing to do without one. Not `queue()`:
     * the bus calls a job's own `queue()`, when it has one, to push it instead of pushing it itself.
     */
    public static function trigger(): void
    {
        if (app(CloudflareDns::class)->configured()) {
            self::dispatch();
        }
    }

    public function handle(CloudflareDns $dns): void
    {
        foreach ($dns->syncAll() as $line) {
            Log::info("CDN DNS: {$line}");
        }
    }
}
