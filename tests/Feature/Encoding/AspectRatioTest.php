<?php

/**
 * `videos.aspect_ratio` used to be `VARCHAR(10)`, so a source whose ffprobe `display_aspect_ratio`
 * reduced to a 5-digit coprime fraction (`44603:19200`, 11 chars) failed preparation with MariaDB
 * error 1406. The column is now 32 chars — enough for any 32-bit rational — and ingestion validates
 * and reduces container values so degenerate (`0:1`, `N/A`) or oversized metadata falls back to the
 * display dimensions instead of truncating.
 */

use App\Models\Project;
use App\Services\CreateVideoStreamsService;
use FFMpeg\FFProbe\DataMapping\Stream as FFStream;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function aspectRatioOf(array $streamAttributes): string
{
    $service = new CreateVideoStreamsService;
    $stream = new FFStream([
        'codec_type' => 'video',
        'width' => 1920,
        'height' => 1080,
        ...$streamAttributes,
    ]);

    return (fn () => $this->sourceAspectRatio($stream))->call($service);
}

it('keeps a long coprime display aspect ratio and stores it on the video', function () {
    $ratio = aspectRatioOf(['display_aspect_ratio' => '44603:19200']);

    expect($ratio)->toBe('44603:19200');

    $video = projectVideo(Project::factory()->create());
    $video->update(['aspect_ratio' => $ratio]);

    expect($video->fresh()->aspect_ratio)->toBe('44603:19200');
});

it('reduces an unreduced display aspect ratio', function () {
    expect(aspectRatioOf(['display_aspect_ratio' => '3840:2160']))->toBe('16:9');
});

it('falls back to the display dimensions for degenerate or malformed display aspect ratios', function (?string $dar) {
    expect(aspectRatioOf(['display_aspect_ratio' => $dar]))->toBe('16:9');
})->with([
    'missing' => [null],
    'empty' => [''],
    'zero numerator' => ['0:1'],
    'zero denominator' => ['16:0'],
    'N/A' => ['N/A'],
    'negative' => ['-16:9'],
    'garbage' => ['wide'],
]);

it('falls back to the display dimensions when the container ratio exceeds the column ceiling', function (string $dar) {
    $ratio = aspectRatioOf(['display_aspect_ratio' => $dar]);

    expect($ratio)->toBe('16:9')
        ->and(strlen($ratio))->toBeLessThanOrEqual(32);
})->with([
    'coprime 64-bit integers past 32 chars' => ['100000000000000001:100000000000000000'],
    'overflows 64-bit integer' => ['999999999999999999999:1'],
]);

it('does not divide by zero when dimensions are invalid before validation runs', function () {
    expect(aspectRatioOf(['width' => 0, 'height' => 0, 'display_aspect_ratio' => '0:1']))->toBe('');
});
