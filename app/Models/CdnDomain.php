<?php

namespace App\Models;

use App\Observers\CdnDomainObserver;
use App\Services\Cdn\CdnHosts;
use App\Services\CertificateService;
use App\Services\CloudflareDns;
use App\Services\EdgeConfigService;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A hostname viewers reach the CDN by. It names the whole fleet, not a node: its DNS points at
 * every proxy ({@see CloudflareDns::syncAll()}), every proxy serves it with the certificate the API
 * issues for it ({@see CertificateService}), and whichever proxy a viewer lands on fetches a
 * segment from the one proxy that caches it ({@see EdgeConfigService::peers()}).
 *
 * The primary is the one links are minted with. The others are fallbacks kept warm — resolving,
 * certified and on the same cache, whose key is the path alone — and promoted by hand when the
 * primary is lost: a registrar suspension, a blocklist, an expired name. Nothing fails over by
 * itself, and links already handed out keep the host they were minted with.
 */
#[ObservedBy(CdnDomainObserver::class)]
class CdnDomain extends Model
{
    protected $fillable = [
        'hostname',
        'is_primary',
        'cloudflare_proxied',
    ];

    /** Never in a response: the panel is shown that a certificate exists, not its key. */
    protected $hidden = [
        'private_key',
    ];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            // Nullable on purpose: null is "as the installation says" (CloudflareSettings).
            'cloudflare_proxied' => 'boolean',
            'private_key' => 'encrypted',
            'certificate_expires_at' => 'datetime',
        ];
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function (self $domain) {
            $domain->hostname = strtolower($domain->hostname);
        });
    }

    public static function primary(): ?self
    {
        return static::where('is_primary', true)->first();
    }

    /**
     * Makes this the domain new links are minted with. One primary at a time, swapped in one
     * transaction so {@see CdnHosts} never reads two, or the old one after the new one.
     */
    public function promote(): void
    {
        DB::transaction(function () {
            static::whereKeyNot($this->id)->where('is_primary', true)->update(['is_primary' => false]);
            $this->forceFill(['is_primary' => true])->save();
        });
    }

    /**
     * Whether the edges have something to serve this domain with. Read raw: the key is stored
     * encrypted, and decrypting it to compare it with null is work for nothing.
     */
    public function hasCertificate(): bool
    {
        return $this->certificate !== null && ($this->getAttributes()['private_key'] ?? null) !== null;
    }

    /**
     * Whether the edges can serve this domain right now. Over HTTPS only with its certificate: an
     * edge refuses at the handshake a name it has none for, so links on it, a probe through it or
     * DNS pointing it at the fleet would all meet a refusal. A plain-HTTP installation (a
     * development stack) needs none.
     */
    public function servable(): bool
    {
        return $this->hasCertificate() || ! Node::tls();
    }
}
