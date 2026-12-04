<?php

namespace App\Http\Controllers\Api;

use App\Data\CdnDomain\StoreCdnDomainData;
use App\Data\CdnDomain\UpdateCdnDomainData;
use App\Data\CdnDomainData;
use App\Http\Controllers\Controller;
use App\Models\CdnDomain;
use App\Models\Node;
use App\Observers\CdnDomainObserver;
use App\Services\CertificateService;
use App\Services\CloudflareDns;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * The CDN domains (see {@see CdnDomain}). Saving one is all an operator does: its records and its
 * certificate follow on their own ({@see CdnDomainObserver}).
 */
class CdnDomainController extends Controller
{
    public function index(CloudflareDns $cloudflare): JsonResponse
    {
        return response()->json([
            'data' => CdnDomainData::collect(CdnDomain::orderByDesc('is_primary')->orderBy('id')->get()),
            'meta' => [
                // What the domains resolve to, for an operator whose DNS is not in Cloudflare and
                // has to keep the records by hand: the addresses the sync would publish.
                'addresses' => CloudflareDns::addresses(Node::servingSet()),
                'cloudflareConfigured' => $cloudflare->configured(),
                // Whether domains need certificates at all: a plain-HTTP installation's do not.
                'tls' => Node::tls(),
            ],
        ]);
    }

    /**
     * The first domain is the primary, there being no other to mint links with. Any later one is
     * a fallback until promoted, which needs the certificate a new domain does not have yet.
     */
    public function store(StoreCdnDomainData $data): JsonResponse
    {
        $domain = CdnDomain::create($data->toDatabase());

        if (CdnDomain::count() === 1) {
            $domain->promote();
        }

        return response()->json(['data' => CdnDomainData::fromModel($domain->fresh())], 201);
    }

    public function update(UpdateCdnDomainData $data, CdnDomain $cdnDomain): JsonResponse
    {
        $attributes = $data->toDatabase();
        $promote = $attributes['is_primary'] ?? false;

        // Links are minted on the primary, so it must be a name the edges can serve. Refused
        // before anything is saved, so a 422 leaves the domain exactly as it was.
        if ($promote && ! $cdnDomain->servable()) {
            throw ValidationException::withMessages(['isPrimary' => 'A domain can become the primary once its certificate is issued.']);
        }

        $cdnDomain->update(Arr::except($attributes, 'is_primary'));

        if ($promote) {
            $cdnDomain->promote();
        }

        return response()->json(['data' => CdnDomainData::fromModel($cdnDomain->fresh())]);
    }

    /**
     * A primary that goes hands the role to the oldest fallback the edges can serve — the oldest
     * of all when none can — so links keep a domain to be minted with while there is any.
     */
    public function destroy(CdnDomain $cdnDomain): JsonResponse
    {
        // Handed over before the delete, so there is a primary at every moment — the delete
        // waits on Cloudflare removing the records, and links minted meanwhile would get a 503.
        if ($cdnDomain->is_primary) {
            $remaining = CdnDomain::whereKeyNot($cdnDomain->id)->orderBy('id')->get();
            ($remaining->first(fn (CdnDomain $domain) => $domain->servable()) ?? $remaining->first())?->promote();
        }

        $cdnDomain->delete();

        return response()->json(['message' => 'Domain deleted']);
    }

    /** Issues the certificate now rather than at the hourly renewal: a first try, or a retry after a fix. */
    public function issueCertificate(CdnDomain $cdnDomain, CertificateService $certificates, CloudflareDns $cloudflare): JsonResponse
    {
        // Rather than a 202 for a request nothing will ever act on.
        if (! Node::tls()) {
            throw ValidationException::withMessages(['certificate' => 'A plain-HTTP installation serves its domains without certificates.']);
        }
        if (! $cloudflare->configured()) {
            throw ValidationException::withMessages(['certificate' => CertificateService::NO_TOKEN]);
        }

        $certificates->request($cdnDomain, force: true);

        return response()->json(['message' => 'Certificate requested'], 202);
    }
}
