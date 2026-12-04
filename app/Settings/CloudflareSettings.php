<?php

namespace App\Settings;

use App\Services\CertificateService;
use App\Services\CloudflareDns;
use Spatie\LaravelSettings\Settings;

/**
 * The Cloudflare account that holds the CDN domains' DNS, when there is one. It points every
 * domain at the proxies ({@see CloudflareDns}) and answers the DNS challenge of their certificates
 * ({@see CertificateService}). Optional for the records, which are then the operator's to keep;
 * needed for the certificates, which the edges cannot serve HTTPS without.
 *
 * Kept here and not in the environment because it is the panel that uses it, on behalf of
 * whoever is deploying — a token in `.env` would need a shell on the API host to set or rotate.
 * No zone is stored: {@see CloudflareDns} finds the one a hostname belongs to among those the
 * token can see, so a fleet spread over several domains needs nothing configured per domain.
 */
class CloudflareSettings extends Settings
{
    /** An API token with Zone:Read and DNS:Edit on the zones the CDN domains live in, or ''. */
    public string $api_token;

    /**
     * Whether the records are created behind Cloudflare's proxy (the orange cloud). Off by
     * default: the edge is already the cache, and a DNS-only record keeps the viewer talking to
     * it directly. The installation's default only — a domain says otherwise in its own
     * `cloudflare_proxied`.
     */
    public bool $proxied;

    public static function group(): string
    {
        return 'cloudflare';
    }

    public static function encrypted(): array
    {
        return ['api_token'];
    }
}
