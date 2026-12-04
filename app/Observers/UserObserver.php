<?php

namespace App\Observers;

use App\Models\User;

class UserObserver
{
    /** What the development stack's first upload needs: a CPU H.264 ladder that plays everywhere. */
    private const STARTER_PRESET = 'hls-h264-multi';

    public function created(User $user): void
    {
        $project = $user->projects()->create(['name' => 'Default Project']);

        // Development only: a fresh checkout should go from the setup screen to a video playing
        // with nothing else to set up. In production an admin chooses the template their fleet and
        // viewers need, and a guess made for them here would be the one every upload falls into.
        if (app()->isLocal()) {
            $preset = config('template-presets.'.self::STARTER_PRESET);

            $project->templates()->create([
                'name' => $preset['name'],
                'query' => $preset['query'],
                'user_id' => $user->id,
            ]);
        }
    }
}
