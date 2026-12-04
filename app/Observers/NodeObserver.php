<?php

namespace App\Observers;

use App\Enums\NodeType;
use App\Jobs\PushEdgeConfigJob;
use App\Jobs\SyncCdnDnsJob;
use App\Models\Node;
use App\Services\NodeService;
use App\Settings\NodeSettings;
use Illuminate\Support\Str;

class NodeObserver
{
    public function __construct(
        private NodeSettings $settings,
    ) {}

    public function creating(Node $node): void
    {
        $node->uuid = Str::uuid()->toString();
    }

    /**
     * The first worker hosts the chunk store, so a new fleet needs nothing configured. Only while
     * there is none: the store holds the in-flight videos' sources and chunks, and moving it
     * because another node came along would strand them.
     */
    public function created(Node $node): void
    {
        if ($node->type === NodeType::WORKER && $this->settings->chunk_store_address === '') {
            $this->settings->chunk_store_address = $node->ip_address;
            $this->settings->save();
        }
    }

    /**
     * A proxy given a new address has no edge there yet: it counts as never deployed — out of the
     * DNS ({@see Node::servingSet()}) and of the pushes — until its deploy, or the probe finding
     * the edge at the new address (an address corrected for the same machine), says otherwise.
     * Otherwise the sync this triggers would point every domain at an empty host and drop the
     * one still serving.
     */
    public function updating(Node $node): void
    {
        if ($node->type === NodeType::PROXY && $node->isDirty('ip_address')) {
            $node->last_healthy_at = null;
        }
    }

    /**
     * A proxy that moves, is switched off or drained changes the set of addresses every domain
     * resolves to; one switched off or drained also leaves the ring the other edges share their
     * caches on. A deploy covers the rest ({@see NodeService::runFullDeploy()}). The push ends
     * with a DNS sync of its own ({@see PushEdgeConfigJob}).
     *
     * Not on a new private address: the edge only listens there from its next deploy, which
     * tells the others. Until then they keep the old one.
     */
    public function updated(Node $node): void
    {
        if ($node->type !== NodeType::PROXY) {
            return;
        }

        if ($node->wasChanged(['is_active', 'is_draining'])) {
            PushEdgeConfigJob::dispatch();
        } elseif ($node->wasChanged('ip_address')) {
            SyncCdnDnsJob::trigger();
        }
    }

    /**
     * Deleting the node that held the chunk store leaves an address nothing answers on; empty, the
     * next worker created claims it, or another one is named in the node environment.
     */
    public function deleted(Node $node): void
    {
        if (($this->settings->chunkStore()[0] ?? null) === $node->ip_address) {
            $this->settings->chunk_store_address = '';
            $this->settings->save();
        }

        // Its place on the other edges' ring goes, and the push's sync takes its addresses out of
        // every domain.
        if ($node->type === NodeType::PROXY) {
            PushEdgeConfigJob::dispatch();
        }
    }
}
