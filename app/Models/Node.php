<?php

namespace App\Models;

use App\Enums\NodeAccel;
use App\Enums\NodeType;
use App\Observers\NodeObserver;
use App\Services\CloudflareDns;
use App\Services\EdgeConfigService;
use App\Services\NodeService;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

#[ObservedBy(NodeObserver::class)]
class Node extends Model
{
    protected $fillable = [
        'name',
        'user',
        'ip_address',
        'type',
        'accel',
        'private_address',
        'is_active',
        'is_draining',
        // Written by the probe and the deploy, never by the API: the Data objects do not expose them.
        'tailscale_ip',
        'health_failures',
        'last_healthy_at',
        'log',
        'env',
    ];

    protected function casts()
    {
        return [
            'type' => NodeType::class,
            'accel' => NodeAccel::class,
            'is_active' => 'boolean',
            'is_draining' => 'boolean',
            'last_healthy_at' => 'datetime',
        ];
    }

    public function videos(): HasMany
    {
        return $this->hasMany(Video::class);
    }

    /**
     * The docker namespace this installation owns. Development and production are separate
     * databases with separate id sequences, so both call their first worker `nukevideo_worker_1` —
     * and a machine is routinely both a production node and the development host at once. Without
     * the split, deploying the dev node would `docker rm -f` the *running production worker* and
     * hand the fleet's chunk volume to the dev store. The workdir has always been keyed by uuid;
     * this is the rest of what a deploy names.
     */
    public static function containerPrefix(): string
    {
        return app()->isLocal() ? 'nukevideo_dev' : 'nukevideo';
    }

    /**
     * The address the panel opens SSH to: the tailnet one once the node has joined, the public one
     * until then. Every SSH call goes through here, so a worker on the tailnet can close port 22
     * to the internet. Only SSH: the DNS records and the chunk store keep using `ip_address`, which
     * is what the viewers and the other workers reach the node by. The panel's host must be on
     * the tailnet too, or every node with a tailnet address becomes unreachable.
     */
    public function sshHost(): string
    {
        return $this->tailscale_ip ?: $this->ip_address;
    }

    /**
     * The scheme every URL to a proxy node is built with: the link the API mints, the URL the
     * health probe fetches and whether the edge terminates TLS itself ({@see NodeService}) all
     * have to agree on this one place.
     * In development it follows APP_URL, so a stack served over HTTPS works exactly like
     * production and a plain-HTTP one keeps working; an APP_URL with no scheme is taken as HTTPS.
     */
    public static function proxyScheme(): string
    {
        // Outside local, always HTTPS, as before this followed APP_URL: a production APP_URL on
        // plain http (TLS terminated in front of the API) must not take the public edge — and the
        // links every player loads — down to http with it.
        if (! app()->isLocal()) {
            return 'https://';
        }

        return (parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'https').'://';
    }

    /** Whether the edges terminate TLS — and so whether the CDN domains need certificates. */
    public static function tls(): bool
    {
        return self::proxyScheme() === 'https://';
    }

    /**
     * The container that makes this node do its job — the Horizon worker on a worker node, the
     * edge's nginx on a proxy. Built from the type and the id only, so it can never be confused with
     * the containers that serve the whole fleet from this host: the storage container is the chunk
     * store every other node reads and writes through, and Vector ships the edge logs. Stopping the
     * node's own service takes it out of rotation; stopping the others takes the cluster down.
     */
    public function serviceContainerName(): string
    {
        return self::containerPrefix()."_{$this->type->value}_{$this->id}";
    }

    /**
     * The chunk store this node runs, when the fleet's chunk store address is its own. Named apart from the
     * service container on purpose, and deliberately absent from {@see deployedContainerNames()}:
     * it is the one container on a node that the *whole fleet* depends on — every other node's
     * `chunks` disk reads and writes through it. Taking a node out of rotation must not take it
     * down; deleting the node does, and then the chunk store needs another address.
     */
    public function storageContainerName(): string
    {
        return self::containerPrefix()."_storage_{$this->id}";
    }

    /**
     * Every container this node's deploy raises on its host and that serves this node alone.
     *
     * Listed unconditionally, whether or not the current settings would still create each one: a
     * `docker stop` on a name that is not there is a no-op, so this never has to reconstruct which
     * settings or which environment the deploy ran under.
     */
    public function deployedContainerNames(): array
    {
        $names = [$this->serviceContainerName()];

        // Vector is deliberately absent, even though a proxy deploy raises it. It reads the Docker
        // socket rather than any single container, so it serves every proxy on the host, not the
        // one being acted on. Listing it here meant deactivating one proxy tore down bandwidth
        // accounting for its neighbours — and left it off after a reboot, since the stop outlives it.
        //
        // Deleting the last proxy on a host takes it; stopping one leaves it running idle, which
        // is the cheaper mistake.
        return $names;
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeProxy($query)
    {
        return $query->where('type', 'proxy');
    }

    public function scopeWorker($query)
    {
        return $query->where('type', 'worker');
    }

    /**
     * Consecutive failed probes before a proxy stops receiving new playback links. The probe
     * runs every minute, so this is three minutes of silence — long enough that a single
     * slow answer or a restart does not move a node's whole catalogue, cold, onto its
     * neighbours, short enough that a dead node stops being handed viewers.
     */
    public const HEALTH_FAILURE_THRESHOLD = 3;

    public function scopeHealthy($query)
    {
        return $query->where('health_failures', '<', self::HEALTH_FAILURE_THRESHOLD);
    }

    /**
     * A proxy viewers may be sent to: active, answering probes and not being drained.
     *
     * `$requireHealthy = false` drops only the probe's verdict, for when no proxy answers at all
     * ({@see servingSet()}): draining is the operator's word and always holds.
     */
    public function scopeRoutable($query, bool $requireHealthy = true)
    {
        $query->proxy()->active()->where('is_draining', false);

        return $requireHealthy ? $query->healthy() : $query;
    }

    /**
     * Whether viewers can reach its address. The one the panel SSHes to is, on a LAN, not one a
     * viewer can use: published, it would be a record that resolves and never answers.
     */
    public function hasPublicAddress(): bool
    {
        return (bool) filter_var($this->ip_address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    /** Deployed at least once: a node only created in the panel has nothing listening yet. */
    public function scopeDeployed($query)
    {
        return $query->whereNotNull('last_healthy_at');
    }

    /**
     * The proxies every domain resolves to ({@see CloudflareDns::syncAll()}): deployed ones, or a
     * name would point at a host with nothing on it. Every routable one that answers the probe, or,
     * when none does, every routable one regardless: that is the probe being wrong for the whole
     * fleet (the API host losing its own network, say), and a name that resolves to nodes that may
     * be down beats one that resolves to nothing at all.
     *
     * @return Collection<int, self>
     */
    public static function servingSet(): Collection
    {
        $nodes = static::routable(requireHealthy: false)->deployed()->orderBy('id')->get();
        $healthy = $nodes->filter->isHealthy()->values();

        return $healthy->isNotEmpty() ? $healthy : $nodes;
    }

    /**
     * The proxies that share their caches ({@see EdgeConfigService::peers()}): the routable ones
     * with a private address, once deployed — before that nothing listens on it. A private
     * address edited in the panel is listed before the node is redeployed onto it; until then the
     * other edges find nothing there and hand its videos to the next peer, which costs cold
     * misses, not errors. Health is not asked: a peer that stops answering is skipped by the other
     * edges on their own within a request, and moving every segment it owns onto its neighbours
     * because of three missed probes would be a cold cache for a fleet's worth of videos.
     *
     * @return Collection<int, self>
     */
    public static function meshPeers(): Collection
    {
        return static::routable(requireHealthy: false)
            ->deployed()
            ->whereNotNull('private_address')
            ->orderBy('id')
            ->get();
    }

    public function isHealthy(): bool
    {
        return $this->health_failures < self::HEALTH_FAILURE_THRESHOLD;
    }

    /**
     * Plain query-builder writes on purpose (`toBase()`): the probe updates many nodes a
     * minute, and none of it is the operator's edit for `updated_at` to record.
     *
     * Only at the address that answered: a probe or a deploy holds the model it loaded, and an
     * address edited meanwhile was not checked by either — the edit took the node out of the DNS
     * ({@see NodeObserver::updating()}), and a stale answer must not put it back at the new one.
     */
    public function markHealthy(): void
    {
        $written = static::whereKey($this->id)->where('ip_address', $this->ip_address)->toBase()
            ->update(['health_failures' => 0, 'last_healthy_at' => now()]);

        if ($written) {
            $this->health_failures = 0;
            $this->last_healthy_at = now();
            // Already in the database: left dirty, a later save of this instance — the deploy's
            // own, minutes on — would write them again over whatever changed meanwhile.
            $this->syncOriginalAttributes(['health_failures', 'last_healthy_at']);
        }
    }

    public function markProbeFailed(): void
    {
        // Capped so a node that is down for a week is not a node that needs a week of good
        // probes — one success is what clears it.
        $failures = min($this->health_failures + 1, 255);
        static::whereKey($this->id)->toBase()->update(['health_failures' => $failures]);
        $this->health_failures = $failures;
        $this->syncOriginalAttribute('health_failures');
    }
}
