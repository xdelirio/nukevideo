<?php

namespace App\Data;

use App\Models\CdnDomain;
use Spatie\LaravelData\Data;

class CdnDomainData extends Data
{
    public function __construct(
        public int $id,
        public string $hostname,
        /** The domain new links are minted with. The others are their fallbacks. */
        public bool $isPrimary,
        /** Behind Cloudflare's proxy; null follows the installation's setting. */
        public ?bool $cloudflareProxied,
        /** Whether the edges have a certificate to serve it with. */
        public bool $hasCertificate,
        public ?string $certificateExpiresAt,
        /** Why the last issuance failed, until one succeeds. */
        public ?string $certificateError,
        public string $createdAt,
    ) {}

    public static function fromModel(CdnDomain $domain): self
    {
        return new self(
            id: $domain->id,
            hostname: $domain->hostname,
            isPrimary: $domain->is_primary,
            cloudflareProxied: $domain->cloudflare_proxied,
            hasCertificate: $domain->hasCertificate(),
            certificateExpiresAt: $domain->certificate_expires_at?->toIso8601String(),
            certificateError: $domain->certificate_error,
            createdAt: $domain->created_at->toIso8601String(),
        );
    }
}
