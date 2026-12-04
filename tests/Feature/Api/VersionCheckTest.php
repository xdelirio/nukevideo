<?php

/**
 * The sidebar's "Update available" ({@see SettingsController::versionCheck()}): how far the running
 * release is behind the latest one on GitHub.
 */

use App\Http\Controllers\Api\SettingsController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Sanctum::actingAs(User::factory()->create(['is_admin' => true]));
    Cache::forget('github_releases');
    Http::fake(['api.github.com/*' => Http::response([
        ['tag_name' => 'v1.2.0', 'draft' => false, 'prerelease' => false],
        ['tag_name' => 'v1.1.0', 'draft' => false, 'prerelease' => false],
    ])]);
});

it('counts the releases since the running one', function () {
    config(['app.version' => '1.1.0']);

    $this->getJson('/api/settings/version')->assertOk()
        ->assertJsonPath('data.latest', 'v1.2.0')
        ->assertJsonPath('data.behind', 1);
});

it('never offers an update to a build from source, nor asks GitHub', function () {
    config(['app.version' => 'dev']);

    $this->getJson('/api/settings/version')->assertOk()
        ->assertJsonPath('data.current', 'dev')
        ->assertJsonPath('data.behind', 0);

    Http::assertNothingSent();
});
