<?php

namespace App\Data\Auth;

use Spatie\LaravelData\Data;

class SetupStatusData extends Data
{
    public function __construct(
        /** True while the instance has no user, which is when the panel shows the setup screen. */
        public bool $required,
    ) {}
}
