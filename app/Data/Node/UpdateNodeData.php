<?php

namespace App\Data\Node;

use App\Data\RequestData;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Mappers\CamelCaseMapper;
use Spatie\LaravelData\Optional;

class UpdateNodeData extends RequestData
{
    public function __construct(
        public string|Optional $name,
        public string|Optional|null $user,
        #[MapInputName(CamelCaseMapper::class)]
        public string|Optional $ipAddress,
        /** Null takes the proxy off the private network; absent leaves it as it is. */
        #[MapInputName(CamelCaseMapper::class)]
        public string|Optional|null $privateAddress,
        #[MapInputName(CamelCaseMapper::class)]
        public bool|Optional $isDraining,
        public string|Optional|null $accel,
        public string|Optional|null $env,
    ) {}

    public static function rules(): array
    {
        $node = request()->route('node');

        return [
            'name' => 'sometimes|string|max:255|unique:nodes,name,'.$node->id,
            // A POSIX login name; see StoreNodeData for why free text cannot be accepted here.
            'user' => ['nullable', 'string', 'max:32', 'regex:/^[a-z_][a-z0-9_-]*$/'],
            'ipAddress' => 'sometimes|ip',
            // An address only; see StoreNodeData for where it ends up.
            'privateAddress' => 'nullable|ipv4',
            'isDraining' => 'sometimes|boolean',
            'accel' => 'nullable|string|in:intel,nvidia',
            'env' => 'nullable|string|max:10000',
        ];
    }
}
