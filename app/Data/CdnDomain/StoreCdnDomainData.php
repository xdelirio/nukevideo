<?php

namespace App\Data\CdnDomain;

use App\Data\RequestData;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Mappers\CamelCaseMapper;

class StoreCdnDomainData extends RequestData
{
    public function __construct(
        public string $hostname,
        /** Behind Cloudflare's proxy; null follows the installation's setting. */
        #[MapInputName(CamelCaseMapper::class)]
        public ?bool $cloudflareProxied = null,
    ) {}

    public static function rules(): array
    {
        return [
            // A DNS name of at least two labels and nothing else. It is written into every edge's
            // nginx config as a server_name and a certificate path, into the playback URLs handed
            // to integrators and into the name lego asks a certificate for: a space, a slash or a
            // semicolon here is a line of nginx config or a file outside the certificates.
            'hostname' => [
                'required', 'string', 'max:253', 'unique:cdn_domains,hostname',
                'regex:/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]([a-z0-9-]*[a-z0-9])?$/i',
            ],
            'cloudflareProxied' => 'nullable|boolean',
        ];
    }
}
