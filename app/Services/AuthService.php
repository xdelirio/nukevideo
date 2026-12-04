<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class AuthService
{
    public function __construct(private UserService $users) {}

    public function login(array $credentials): void
    {
        if (! Auth::attempt($credentials, true)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials do not match our records.'],
            ]);
        }
    }

    public function logout(): void
    {
        Auth::logout();
    }

    /**
     * An instance with no user has nobody who could sign in, so its first visitor creates the
     * admin from the panel instead of from a terminal. The empty table is the switch: once one
     * user exists, setup is closed for good, with no setting to forget to turn off. The trade is
     * the window before that first account, in which whoever reaches the panel first becomes the
     * admin, so the docs say to create it right after the first start.
     */
    public function setupRequired(): bool
    {
        return ! User::query()->exists();
    }

    /**
     * Under a lock, because the check and the insert are two statements: two requests arriving
     * together on an empty table would both pass the check and both create an admin. A row lock
     * cannot serve here, as there is no row yet to lock. The loser waits, finds the winner's user
     * and is refused.
     */
    public function setup(array $data): User
    {
        return Cache::lock('setup', 10)->block(5, function () use ($data) {
            abort_unless($this->setupRequired(), 403, 'This instance is already set up.');

            $user = $this->users->create([...$data, 'is_admin' => true]);

            Auth::login($user, true);

            return $user;
        });
    }
}
