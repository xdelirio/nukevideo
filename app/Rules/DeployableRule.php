<?php

namespace App\Rules;

use App\Models\Node;
use App\Services\NodeService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A deploy needs settings of the installation's own: the SSH key, the chunk store's address for a
 * worker, the token secret for a proxy ({@see NodeService::deployBlockers()}). Checked in the
 * request because the deploy itself runs queued: refused there, it only failed later in the
 * operation's log, where nobody was looking yet.
 */
class DeployableRule implements ValidationRule
{
    /** Runs although the request carries no such field: the node comes from the route. */
    public bool $implicit = true;

    /** The node from the route; null when the value is the list of node ids of a fleet deploy. */
    public function __construct(private ?Node $node = null) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $types = $this->node
            ? [$this->node->type]
            : (is_array($value) ? Node::whereKey($value)->distinct()->pluck('type')->all() : []);

        $blockers = collect($types)
            ->flatMap(fn ($type) => app(NodeService::class)->deployBlockers($type))
            ->unique();

        foreach ($blockers as $blocker) {
            $fail($blocker);
        }
    }
}
