<?php

declare(strict_types=1);

namespace App\Services\Cdn;

use App\Data\VideoData;
use App\Models\CdnDomain;
use App\Models\Node;
use App\Providers\AppServiceProvider;

/**
 * The hostname links are minted with: the primary domain. The other domains are standbys — already
 * resolving to every proxy, already holding a certificate, sharing the same cache, since the
 * edges' cache key is the path alone — and one takes over when it is promoted, never by itself.
 *
 * A domain names the whole fleet — its DNS points at every proxy, and the proxies share their
 * caches among themselves — so nothing here picks a node: which proxy serves a viewer is the
 * resolver's choice, and which one caches a video is the edges' (`edge_owners`). What is left for
 * the API is whether there is anything to send a viewer to at all.
 *
 * Resolved once per request rather than once per call. A listing resolves a thumbnail AND a
 * storyboard URL per row ({@see VideoData::fromModel}), and asking the database twice for each of
 * them was fifty queries a page for an answer that cannot change inside one request. Bound
 * `scoped` ({@see AppServiceProvider}), so the answer lives exactly as long as the request or job
 * that asked for it: a domain promoted or a fleet drained reaches the next link, not the next TTL.
 */
class CdnHosts
{
    /**
     * Null when there is nothing a link could reach — no domain, or no proxy that is switched on
     * and not being drained. The probe's verdict is not asked: a proxy that stops answering leaves
     * the DNS ({@see Node::servingSet()}), and a link to the domain stays good either way.
     */
    public function primary(): ?string
    {
        return once(fn () => Node::routable(requireHealthy: false)->exists()
            ? CdnDomain::where('is_primary', true)->value('hostname')
            : null);
    }
}
