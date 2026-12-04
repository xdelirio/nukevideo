<?php

/**
 * In development the first upload should need nothing but the admin the setup screen creates, so
 * the default project comes with a template. Production is left alone: there an admin chooses the
 * template their fleet and their viewers need.
 */

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('gives the default project a template from the H.264 preset in development', function () {
    app()->detectEnvironment(fn () => 'local');

    $template = User::factory()->create()->projects()->first()->templates()->sole();

    expect($template->name)->toBe('H.264 (HLS + DASH)')
        ->and($template->enabled)->toBeTrue()
        ->and($template->query)->toBe(config('template-presets.hls-h264-multi.query'));
});

it('creates no template outside development', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(User::factory()->create()->projects()->first()->templates()->count())->toBe(0);
});
