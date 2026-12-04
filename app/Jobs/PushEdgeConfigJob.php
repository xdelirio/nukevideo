<?php

namespace App\Jobs;

use App\Services\CloudflareDns;
use App\Services\EdgeConfigService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Hands every deployed proxy its current edge config — certificates, domains, peers — and reloads
 * it ({@see EdgeConfigService::pushAll()}), then brings the DNS in line. Dispatched when any of
 * those changes: a certificate issued, a domain removed, a proxy deployed, drained or deleted.
 *
 * The DNS after the files: a domain's first certificate is what lets the sync point it at the
 * fleet ({@see CloudflareDns::syncAll()}), and that should wait until the edges can serve it.
 *
 * Unique until it starts, like {@see SyncCdnDnsJob}: a change during a push needs a push of its
 * own, since the running one may already have read the fleet.
 */
class PushEdgeConfigJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // On the API host, which holds the SSH key and the certificates' private keys, on the node
    // operations' connection: one SSH session per proxy outlasts `default`'s 60 s supervisor and
    // its 90 s redelivery (config/queue.php).
    public const CONNECTION = RunNodeOperationJob::CONNECTION;

    public const QUEUE = RunNodeOperationJob::QUEUE;

    // A proxy that missed the push — a reboot, a blip — is tried once more a few minutes on
    // (handle() releases it), rather than serving old files, or refusing a new domain the DNS
    // already points at it, until the daily run. Released, not thrown: a node down for good is a
    // logged warning, not a failed job every time anything changes.
    public $tries = 2;

    public $backoff = 0;

    private const RETRY_AFTER = 300;

    // Each node is one short SSH session (60 s cap); this covers a fleet of a dozen gone silent.
    public $timeout = 900;

    // A job lost before it started (a flushed queue) would otherwise hold the lock, and swallow
    // every push after it, for good.
    public $uniqueFor = 1800;

    public function __construct()
    {
        $this->onConnection(self::CONNECTION)->onQueue(self::QUEUE);
    }

    public function handle(EdgeConfigService $edges): void
    {
        $ok = $edges->pushAll();

        SyncCdnDnsJob::trigger();

        if (! $ok && $this->attempts() < $this->tries) {
            $this->release(self::RETRY_AFTER);
        }
    }
}
