<?php

/**
 * First-run setup: on an instance with no user, the panel's first visitor creates the admin. The
 * empty users table is the only switch, so once anyone exists the route must refuse everything.
 */

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

// The panel's requests are stateful (session cookie), which is what lets setup sign the admin in.
beforeEach(fn () => $this->withHeader('Referer', 'http://localhost'));

$admin = ['name' => 'Ops', 'email' => 'ops@example.com', 'password' => 'correct-horse'];

it('reports setup as required only while there is no user', function () {
    $this->getJson('/api/setup')->assertOk()->assertExactJson(['data' => ['required' => true]]);

    User::factory()->create();

    $this->getJson('/api/setup')->assertOk()->assertExactJson(['data' => ['required' => false]]);
});

it('creates the first user as a signed-in admin with a default project', function () use ($admin) {
    $this->postJson('/api/setup', $admin)->assertCreated();

    $user = User::where('email', 'ops@example.com')->firstOrFail();

    expect($user->is_admin)->toBeTrue()
        ->and(Hash::check('correct-horse', $user->password))->toBeTrue()
        ->and($user->projects()->count())->toBe(1);

    $this->assertAuthenticatedAs($user);
    $this->getJson('/api/me')->assertOk()->assertJsonPath('data.isAdmin', true);
});

it('refuses once any user exists, admin or not', function () use ($admin) {
    User::factory()->create(['is_admin' => false]);

    $this->postJson('/api/setup', $admin)->assertForbidden();

    expect(User::where('email', 'ops@example.com')->exists())->toBeFalse();
    $this->assertGuest();
});

it('closes after the first admin is created', function () use ($admin) {
    $this->postJson('/api/setup', $admin)->assertCreated();
    auth()->guard('web')->logout();

    $this->postJson('/api/setup', [...$admin, 'email' => 'second@example.com'])->assertForbidden();

    expect(User::count())->toBe(1);
});

it('validates like any other new user', function () use ($admin) {
    $this->postJson('/api/setup', [...$admin, 'password' => 'short'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password');

    expect(User::count())->toBe(0);
});

it('creates the admin for a client without a session too', function () use ($admin) {
    $this->withoutHeader('Referer')->postJson('/api/setup', $admin)->assertCreated();

    expect(User::where('email', 'ops@example.com')->value('is_admin'))->toBeTrue();
});
