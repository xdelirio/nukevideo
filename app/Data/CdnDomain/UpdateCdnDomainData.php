<?php

namespace App\Data\CdnDomain;

use App\Data\RequestData;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Mappers\CamelCaseMapper;
use Spatie\LaravelData\Optional;

/**
 * What can change on a domain. Not its name: a new name is a new domain — its own records, its own
 * certificate — and editing it in place would leave the old name's behind.
 */
class UpdateCdnDomainData extends RequestData
{
    public function __construct(
        /** True promotes the domain to primary; a primary is replaced by promoting another. */
        #[MapInputName(CamelCaseMapper::class)]
        public bool|Optional $isPrimary,
        /** Null goes back to following the installation's setting; absent leaves it as it is. */
        #[MapInputName(CamelCaseMapper::class)]
        public bool|Optional|null $cloudflareProxied,
    ) {}

    public static function rules(): array
    {
        return [
            'isPrimary' => 'sometimes|accepted',
            'cloudflareProxied' => 'nullable|boolean',
        ];
    }
}
