<?php

/**
 * A failed package or sidecar pass settles the video at once, with its own cause. The completion
 * used to throw on the reason it was given and roll the FAILED status back, leaving the video for
 * the reaper 41 minutes later with a generic one.
 */

use App\Jobs\EncodeSidecarTracksJob;
use App\Jobs\PackageVideoJob;
use App\Models\Project;
use App\Support\MediaDuration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('chunks');
    // Settling the video clears its chunk progress, a Redis hash; no Redis in CI.
    Redis::shouldReceive('del')->andReturn(1);
});

function failureReason(int $videoId): ?string
{
    return Activity::where('subject_id', $videoId)->where('event', 'video_failed')->first()?->properties['reason'];
}

it('records a failed package pass with its reason', function () {
    $video = projectVideo(Project::factory()->create(), status: 'uploading');
    $video->outputs()->create(['status' => 'running']);

    (new PackageVideoJob($video->id))->failed(new RuntimeException('shaka-packager died'));

    expect($video->fresh()->status)->toBe('failed')
        ->and(failureReason($video->id))->toBe('shaka-packager died');
});

it('records a failed sidecar pass with its reason', function () {
    $video = projectVideo(Project::factory()->create(), status: 'running');
    $video->outputs()->create(['status' => 'running']);
    $audio = $video->streams()->create(['path' => "{$video->ulid}/audio/a.mp4", 'type' => 'audio', 'meta' => []]);

    (new EncodeSidecarTracksJob($video->id, '/tmp/src.mkv', EncodeSidecarTracksJob::passKey($audio)))->failed(new RuntimeException('opus encoder died'));

    expect($video->fresh()->status)->toBe('failed')
        ->and(failureReason($video->id))->toBe('opus encoder died');
});

it('never holds the package lock forever', function () {
    $job = new PackageVideoJob(1);

    expect($job->uniqueFor)->toBeGreaterThanOrEqual($job->timeout * $job->tries);
});

it('surfaces shaka-packager error lines ahead of verbose demuxer info logs', function () {
    $stderr = implode("\n", [
        ...array_fill(0, 20, "I1212 07:07:05.596411 138731 demuxer.cc:94] Demuxer::Run() on file '/gather/audio/a.mp4'."),
        "E1212 07:07:05.610000 138731 mp4_media_parser.cc:395] Error parsing mp4 file '/gather/audio/empty.mp4'",
        'E1212 07:07:05.611000 138730 packager_main.cc:679] Packaging Error: 8 (PARSER_FAILURE): Cannot parse media file',
    ]);

    $formatted = PackageVideoJob::formatPackagerError($stderr);

    expect($formatted)
        ->toContain('E1212 07:07:05.610000')
        ->toContain('PARSER_FAILURE')
        ->not->toContain('Demuxer::Run()');
});

it('skips an empty 0-sample audio mp4 before handing inputs to shaka-packager', function () {
    $dir = sys_get_temp_dir().'/nukevideo-empty-audio-'.Str::random(8);
    mkdir("{$dir}/video", 0755, true);
    mkdir("{$dir}/audio", 0755, true);

    try {
        $video = projectVideo(Project::factory()->create(), status: 'uploading');
        $output = $video->outputs()->create(['status' => 'running']);

        $vStream = $video->streams()->create([
            'path' => "{$video->ulid}/video/v.mp4",
            'type' => 'video',
            'height' => 720,
            'meta' => [],
        ]);
        $goodAudio = $video->streams()->create([
            'path' => "{$video->ulid}/audio/good.mp4",
            'type' => 'audio',
            'name' => 'Español',
            'language' => 'spa',
            'meta' => [],
        ]);
        $emptyAudio = $video->streams()->create([
            'path' => "{$video->ulid}/audio/empty.mp4",
            'type' => 'audio',
            'name' => 'Ghost',
            'language' => 'kor',
            'meta' => [],
        ]);
        $output->streams()->attach([$vStream->id, $goodAudio->id, $emptyAudio->id]);
        $output->load('streams');

        Process::timeout(60)->run(sprintf(
            'ffmpeg -hide_banner -v error -y -f lavfi -i testsrc2=s=160x90:r=24:d=1 -c:v libx264 -preset ultrafast -f mp4 %s',
            escapeshellarg("{$dir}/{$vStream->relativePath()}"),
        ))->throw();
        Process::timeout(60)->run(sprintf(
            'ffmpeg -hide_banner -v error -y -f lavfi -i sine=d=1 -c:a libopus -f mp4 %s',
            escapeshellarg("{$dir}/{$goodAudio->relativePath()}"),
        ))->throw();
        Process::timeout(60)->run(sprintf(
            'ffmpeg -hide_banner -v error -y -f lavfi -i sine=d=1 -t 0 -c:a libopus -f mp4 %s',
            escapeshellarg("{$dir}/{$emptyAudio->relativePath()}"),
        ))->throw();

        expect(MediaDuration::isEmpty("{$dir}/{$emptyAudio->relativePath()}"))->toBeTrue()
            ->and(MediaDuration::isEmpty("{$dir}/{$goodAudio->relativePath()}"))->toBeFalse();

        $inputs = (fn () => $this->resolveInputs($output, $dir))->call(new PackageVideoJob($video->id));

        expect(array_column($inputs, 'ulid'))->toBe([$vStream->ulid, $goodAudio->ulid]);
    } finally {
        File::deleteDirectory($dir);
    }
});
