<?php

namespace App\Data;

use Spatie\LaravelData\Data;

/**
 * One step of the setup checklist. The key names the step and the panel words it: display copy
 * belongs to whoever displays it. `detail` carries what went wrong when the step can say more than
 * "not done" — S3's own message, or why a domain's certificate was refused.
 */
class SetupStepData extends Data
{
    public function __construct(
        public string $key,
        public bool $done,
        public ?string $detail = null,
    ) {}
}
