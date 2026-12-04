<?php

/**
 * A film with many audio tracks used to encode every rung of every track in one ffmpeg pass, and a
 * pass stages nothing until it ends: on a loaded node that pass overran the job twice and the video
 * failed with all of its audio lost. One pass per rung bounds each pass, and a timeout costs only
 * the rung it cut. The tracks copies stay one per source track, which both of its rungs read.
 */

use App\Jobs\EncodeSidecarTracksJob;
use Illuminate\Database\Eloquent\Collection;

function sidecarStream(int $id, string $type, int $index, string $channels = '2')
{
    $stream = matrixStream(['channels' => $channels, 'audio_codec' => 'libopus'], $type, ['index' => $index]);
    $stream->id = $id;
    $stream->ulid = "stream-{$id}";

    return $stream;
}

it('runs one pass per audio rung, and copies each source track once for all of its rungs', function () {
    $streams = new Collection([
        sidecarStream(1, 'audio', 1, '2'),
        sidecarStream(2, 'audio', 1, '6'),
        sidecarStream(3, 'audio', 2, '2'),
        sidecarStream(4, 'audio', 2, '6'),
        sidecarStream(5, 'audio', 3, '2'),
    ]);

    $passes = EncodeSidecarTracksJob::passes($streams);

    expect($passes->map(fn ($pass) => $pass->pluck('id')->all())->values()->all())
        ->toBe([[1], [2], [3], [4], [5]])
        ->and(EncodeSidecarTracksJob::copies($streams))
        ->toBe(['audio 0:1' => ['0:1'], 'audio 0:2' => ['0:2'], 'audio 0:3' => ['0:3']]);
});

it('keeps every subtitle in a pass of its own, apart from the audio', function () {
    $passes = EncodeSidecarTracksJob::passes(new Collection([
        sidecarStream(1, 'audio', 1),
        sidecarStream(2, 'subtitle', 4),
        sidecarStream(3, 'subtitle', 5),
    ]));

    expect($passes)->toHaveCount(2)
        ->and($passes->first(fn ($pass) => $pass->first()->type === 'subtitle')->pluck('id')->all())->toBe([2, 3])
        ->and($passes->every(fn ($pass) => $pass->pluck('type')->unique()->count() === 1))->toBeTrue()
        ->and(EncodeSidecarTracksJob::copies(new Collection([sidecarStream(2, 'subtitle', 4), sidecarStream(3, 'subtitle', 5)])))
        ->toBe(['subtitle' => ['0:4', '0:5']]);
});
