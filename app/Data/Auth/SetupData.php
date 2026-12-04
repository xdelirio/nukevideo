<?php

namespace App\Data\Auth;

use App\Data\RequestData;
use Spatie\LaravelData\Attributes\Validation\Email;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;

/**
 * The first administrator, created from the panel on a fresh install. The same rules as
 * StoreUserData, minus `isAdmin`: this account is an admin by definition, and a field for it
 * would only be a field to ignore. No `Unique` on the email: there is no other user to clash with.
 */
class SetupData extends RequestData
{
    public function __construct(
        #[Max(255)]
        public string $name,
        #[Email]
        public string $email,
        #[Min(8)]
        public string $password,
    ) {}
}
