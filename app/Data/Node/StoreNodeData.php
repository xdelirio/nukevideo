<?php

namespace App\Data\Node;

use App\Data\RequestData;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Mappers\CamelCaseMapper;
use Spatie\LaravelData\Optional;

class StoreNodeData extends RequestData
{
    public function __construct(
        public string $name,
        #[MapInputName(CamelCaseMapper::class)]
        public string $ipAddress,
        public string $type,
        public ?string $accel,
        public string|Optional $user,
        /** A proxy's address on the private network, where the other edges reach it. */
        #[MapInputName(CamelCaseMapper::class)]
        public ?string $privateAddress = null,
    ) {}

    public static function rules(): array
    {
        return [
            'name' => 'required|string|max:255|unique:nodes,name',
            // A POSIX login name. It is interpolated into the paths of the SSH deploy script, so
            // free text here is a shell injection on the node — and even an honest value carrying
            // a quote or a `$` breaks the deploy with an unreadable bash error.
            'user' => ['string', 'max:32', 'regex:/^[a-z_][a-z0-9_-]*$/'],
            'ipAddress' => 'required|ip',
            'type' => 'required|string|in:worker,proxy',
            'accel' => 'nullable|string|in:intel,nvidia',
            // An address and nothing else: it is written into every edge's nginx config as a peer
            // and into the node's `docker run` as the address its peer port is published on.
            'privateAddress' => 'nullable|ipv4',
        ];
    }
}
