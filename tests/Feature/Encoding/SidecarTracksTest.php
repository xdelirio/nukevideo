<?php

/**
 * A video's audio and subtitles used to encode in ONE job, pass after pass inside one timeout, and
 * every pass read the whole source: a film's tracks are interleaved with its picture, so a pass
 * after a single audio track reads every byte of the file. Three films with six to eight audio
 * tracks failed in one afternoon that way. Preparation now copies the tracks out of the source it
 * already holds on local disk, one file per source track, and each audio rung and the subtitles
 * are a job of their own that reads only its track's copy.
 */

use App\Exceptions\EncodeInterruptedException;
use App\Jobs\EncodeSidecarTracksJob;
use App\Jobs\PrepareVideoJob;
use App\Models\Project;
use App\Models\Video;
use App\Services\EncodeCommandBuilder;
use App\Services\VideoService;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeout;
use Symfony\Component\Process\Process as SymfonyProcess;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('chunks');
    Storage::disk('chunks')->buildTemporaryUrlsUsing(fn (string $path) => "http://mirror.test/{$path}");
});

const SOURCE_TRACKS = ['0:1', '0:3', '0:5'];

/** A film with two source audio tracks (the first with a stereo and a 5.1 rung) and a subtitle. */
function tracksVideo(string $status = 'running'): Video
{
    $video = projectVideo(Project::factory()->create(), status: $status);

    foreach ([[1, '2'], [1, '6'], [3, '2']] as [$index, $channels]) {
        $video->streams()->create([
            'path' => "{$video->ulid}/audio/".Str::ulid().'.mp4',
            'type' => 'audio',
            'input_params' => ['audio_codec' => 'libopus', 'channels' => $channels],
            'meta' => ['index' => $index, 'source_end' => 10.0],
        ]);
    }

    $video->streams()->create([
        'path' => "{$video->ulid}/subtitle/".Str::ulid().'.vtt',
        'type' => 'subtitle',
        'meta' => ['index' => 5],
    ]);

    return $video;
}

/** ffmpeg that writes every output it is asked for, and an ffprobe that reads a whole track. */
function fakeSidecarEncodes(): void
{
    Process::fake(function (PendingProcess $process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;

        if (str_starts_with($command, 'ffprobe')) {
            return Process::result("10.0\n");
        }

        preg_match_all('/"([^"]+\.(mp4|vtt))"/', $command, $outputs, PREG_SET_ORDER);

        foreach ($outputs as [, $path, $ext]) {
            @mkdir(dirname($path), 0755, true);
            file_put_contents($path, $ext === 'vtt' ? "WEBVTT\n" : 'opus');
        }

        return Process::result();
    });
}

/** Every ffmpeg the fake was handed, in order. */
function ranFfmpeg(): Collection
{
    $commands = collect();

    // assertRan stops at its first match; a truth test that never matches walks them all.
    Process::assertDidntRun(function (PendingProcess $process) use ($commands) {
        $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;

        if (str_starts_with($command, 'ffmpeg')) {
            $commands->push($command);
        }

        return false;
    });

    return $commands;
}

/** The pass of the `$n`th audio rung, in the order {@see tracksVideo()} creates them. */
function audioPass(Video $video, int $n): string
{
    return 'audio '.$video->streams()->where('type', 'audio')->orderBy('id')->get()[$n]->ulid;
}

/** The job preparation dispatches for `$pass`: reading its own track's copy, staged unless told otherwise. */
function passJob(Video $video, string $pass, bool $staged = true): EncodeSidecarTracksJob
{
    $streams = $video->streams()->whereIn('type', ['audio', 'subtitle'])->get();
    $copy = EncodeSidecarTracksJob::copyKey(EncodeSidecarTracksJob::passes($streams)[$pass]->first());
    $targets = EncodeSidecarTracksJob::copies($streams)[$copy];
    $tracksPath = $video->tracksMirrorPath($targets);

    if ($staged) {
        Storage::disk('chunks')->put($tracksPath, 'mka');
    }

    return new EncodeSidecarTracksJob($video->id, "{$video->ulid}/source/original.mkv", $pass, $tracksPath, array_flip($targets));
}

describe('a pass', function () {
    it('encodes only its own rung, from its track\'s copy, under its index there', function () {
        fakeSidecarEncodes();
        $video = tracksVideo();

        passJob($video, audioPass($video, 0))->handle();

        $commands = ranFfmpeg();
        $audio = $video->streams()->where('type', 'audio')->orderBy('id')->get();

        expect($commands)->toHaveCount(1)
            ->and($commands->first())->toContain('mirror.test/'.$video->tracksMirrorPath(['0:1']))
            ->and(substr_count($commands->first(), '-map 0:0 '))->toBe(1)
            ->and($commands->first())->not->toContain('original.mkv')
            // Where the source puts every track, not where the copy's own first packet would.
            ->and(strpos($commands->first(), '-copyts'))->toBeLessThan(strpos($commands->first(), '-i '))
            ->and(Storage::disk('chunks')->exists($audio[0]->stagingPath()))->toBeTrue()
            // The same track's 5.1: a job of its own, its decode not tied to the stereo's.
            ->and(Storage::disk('chunks')->exists($audio[1]->stagingPath()))->toBeFalse()
            ->and(Storage::disk('chunks')->exists($audio[2]->stagingPath()))->toBeFalse();
    });

    it('gives every audio rung a pass of its own and every subtitle one together', function () {
        $video = tracksVideo();
        $video->streams()->create([
            'path' => "{$video->ulid}/subtitle/".Str::ulid().'.vtt',
            'type' => 'subtitle',
            'meta' => ['index' => 6],
        ]);

        $passes = EncodeSidecarTracksJob::passes($video->streams()->whereIn('type', ['audio', 'subtitle'])->orderBy('id')->get());

        expect($passes->keys()->all())->toBe([audioPass($video, 0), audioPass($video, 1), audioPass($video, 2), 'subtitle'])
            ->and($passes['subtitle'])->toHaveCount(2);
    });

    it('reads the subtitles from the copy too', function () {
        fakeSidecarEncodes();
        $video = tracksVideo();

        passJob($video, 'subtitle')->handle();

        expect(ranFfmpeg()->first())->toContain('mirror.test/'.$video->tracksMirrorPath(['0:5']))
            ->toContain('-map 0:0 -c:s webvtt')
            ->and(Storage::disk('chunks')->exists($video->streams()->where('type', 'subtitle')->first()->stagingPath()))->toBeTrue();
    });

    it('reads the source when the copy never reached the mirror', function () {
        fakeSidecarEncodes();
        $video = tracksVideo();

        passJob($video, audioPass($video, 2), staged: false)->handle();

        $command = ranFfmpeg()->first();

        expect($command)->toContain('original.mkv')
            ->and($command)->toContain('-map 0:3 ')
            ->and($command)->not->toContain('-copyts');
    });

    it('reads the source for a track the copy does not hold', function () {
        fakeSidecarEncodes();
        $video = tracksVideo();
        $tracksPath = $video->tracksMirrorPath(['0:1']);
        Storage::disk('chunks')->put($tracksPath, 'mka');

        (new EncodeSidecarTracksJob($video->id, "{$video->ulid}/source/original.mkv", audioPass($video, 2), $tracksPath, ['0:1' => 0]))->handle();

        expect(ranFfmpeg()->first())->toContain('original.mkv')->toContain('-map 0:3 ');
    });

    it('falls back to the source when reading the tracks copy fails', function () {
        $video = tracksVideo();
        $tracksPath = $video->tracksMirrorPath(['0:5']);

        Process::fake(function (PendingProcess $process) use ($tracksPath) {
            $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;

            if (str_contains($command, $tracksPath)) {
                return Process::result(errorOutput: 'Error opening input: End of file', exitCode: 1);
            }

            preg_match_all('/"([^"]+\.vtt)"/', $command, $outputs, PREG_SET_ORDER);
            foreach ($outputs as [, $path]) {
                @mkdir(dirname($path), 0755, true);
                file_put_contents($path, "WEBVTT\n");
            }

            return Process::result();
        });

        passJob($video, 'subtitle')->handle();

        $commands = ranFfmpeg();

        expect($commands)->toHaveCount(2)
            ->and($commands[0])->toContain($tracksPath)->toContain('-map 0:0 ')
            ->and($commands[1])->toContain('original.mkv')->toContain('-map 0:5 ')->not->toContain('-copyts')
            ->and(Storage::disk('chunks')->exists($video->streams()->where('type', 'subtitle')->first()->stagingPath()))->toBeTrue();
    });

    it('does not fall back to the source when killed by a worker shutdown signal', function () {
        $video = tracksVideo();

        Process::fake(fn () => Process::result(errorOutput: 'Exiting normally, received signal 15.', exitCode: 255));

        expect(fn () => passJob($video, 'subtitle')->handle())->toThrow(EncodeInterruptedException::class);
        expect(ranFfmpeg())->toHaveCount(1);
    });

    it('does not fall back to the source when the pass times out', function () {
        $video = tracksVideo();
        $calls = 0;

        Process::fake(function () use (&$calls) {
            $calls++;

            throw new ProcessTimedOutException(
                new SymfonyTimeout(new SymfonyProcess(['ffmpeg']), SymfonyTimeout::TYPE_GENERAL),
                Process::result(),
            );
        });

        expect(fn () => passJob($video, 'subtitle')->handle())->toThrow(ProcessTimedOutException::class);
        expect($calls)->toBe(1);
    });

    it('locks per pass, so the passes of one video run side by side', function () {
        $video = tracksVideo();

        expect(passJob($video, audioPass($video, 0))->uniqueId())->toBe("{$video->id}:".audioPass($video, 0))
            ->and(passJob($video, 'subtitle')->uniqueId())->toBe("{$video->id}:subtitle");
    });

    it('records its failure on its own tracks only', function () {
        // Settling the video clears its chunk progress, a Redis hash; no Redis in CI.
        Redis::shouldReceive('del')->andReturn(1);
        $video = tracksVideo();

        passJob($video, audioPass($video, 2))->failed(new RuntimeException('opus encoder died'));

        $errors = $video->streams()->whereIn('type', ['audio', 'subtitle'])->orderBy('id')->pluck('error_log')->all();

        expect($errors)->toBe([null, null, 'opus encoder died', null]);
    });
});

describe('a retry', function () {
    it('blocks a retry while any pass holds its lock', function () {
        $video = tracksVideo(status: 'failed');
        $service = app(VideoService::class);

        foreach ([audioPass($video, 0), audioPass($video, 2), 'subtitle'] as $pass) {
            $lock = Cache::lock(UniqueLock::getKey(new EncodeSidecarTracksJob($video->id, '', $pass)), 60);
            $lock->get();

            expect($service->sidecarPassRunning($video))->toBeTrue();

            $lock->release();
        }

        expect($service->sidecarPassRunning($video))->toBeFalse();
    });
});

describe('preparation', function () {
    function dispatchPasses(Video $video): void
    {
        $job = new PrepareVideoJob($video->id, 'uploads/film.mkv');
        $mirrorPath = $video->sourceMirrorPath('mkv');
        $localPath = Storage::disk('local')->path($mirrorPath);

        (fn () => $this->dispatchSidecarPasses($video, $mirrorPath, $localPath))->call($job);
    }

    it('copies every track in one read, each to a file of its own, and hands each pass its track\'s', function () {
        Queue::fake();
        Process::fake();
        $video = tracksVideo();
        $local = fn (string $target) => Storage::disk('local')->path($video->tracksMirrorPath([$target]));

        dispatchPasses($video);

        Process::assertRanTimes(fn (PendingProcess $p) => is_array($p->command) && $p->command[0] === 'ffmpeg', 1);
        Process::assertRan(fn (PendingProcess $p) => is_array($p->command) && implode(' ', $p->command) === implode(' ', [
            'ffmpeg -hide_banner -v error -y -i', Storage::disk('local')->path($video->sourceMirrorPath('mkv')),
            '-map 0:1 -c copy -f matroska', $local('0:1'),
            '-map 0:3 -c copy -f matroska', $local('0:3'),
            '-map 0:5 -c copy -f matroska', $local('0:5'),
        ]));

        $pushed = Queue::pushed(EncodeSidecarTracksJob::class);

        // On their own queue: on `orchestration` a film's passes held every preparation slot.
        expect($pushed->map->queue->unique()->all())->toBe(['sidecar'])
            ->and($pushed->map->pass->all())->toBe([audioPass($video, 0), audioPass($video, 1), audioPass($video, 2), 'subtitle'])
            ->and($pushed->map->tracksPath->all())->toBe(array_map(fn (string $t) => $video->tracksMirrorPath([$t]), ['0:1', '0:1', '0:3', '0:5']))
            ->and($pushed->map->trackMap->all())->toBe([['0:1' => 0], ['0:1' => 0], ['0:3' => 0], ['0:5' => 0]]);
    });

    it('leaves every pass on the source when the copy fails', function () {
        Queue::fake();
        // An MP4's mov_text subtitles, which Matroska cannot hold as they are.
        Process::fake(fn (PendingProcess $p) => is_array($p->command) && $p->command[0] === 'ffmpeg'
            ? Process::result(errorOutput: 'Subtitle codec mov_text is not supported', exitCode: 1)
            : Process::result());
        $video = tracksVideo();

        dispatchPasses($video);

        $pushed = Queue::pushed(EncodeSidecarTracksJob::class);

        expect($pushed)->toHaveCount(4)
            ->and($pushed->every(fn ($job) => $job->tracksPath === null && $job->trackMap === []))->toBeTrue();
    });

    it('keeps a copy a previous run staged instead of rewriting it under the passes reading it', function () {
        Queue::fake();
        Process::fake();
        $video = tracksVideo();
        foreach (SOURCE_TRACKS as $target) {
            Storage::disk('chunks')->put($video->tracksMirrorPath([$target]), 'mka');
        }

        dispatchPasses($video);

        Process::assertNothingRan();
        expect(Queue::pushed(EncodeSidecarTracksJob::class)->every(fn ($job) => $job->tracksPath !== null))->toBeTrue();
    });

    it('makes only the copies a previous run did not stage', function () {
        Queue::fake();
        Process::fake();
        $video = tracksVideo();
        Storage::disk('chunks')->put($video->tracksMirrorPath(['0:1']), 'mka');

        dispatchPasses($video);

        Process::assertRan(function (PendingProcess $p) {
            $command = is_array($p->command) ? implode(' ', $p->command) : '';

            return str_starts_with($command, 'ffmpeg') && ! str_contains($command, '-map 0:1 ')
                && str_contains($command, '-map 0:3 ') && str_contains($command, '-map 0:5 ');
        });
        expect(Queue::pushed(EncodeSidecarTracksJob::class)->every(fn ($job) => $job->tracksPath !== null))->toBeTrue();
    });

    it('skips staging an unreadable copy and leaves only that pass on the source', function () {
        Queue::fake();
        $video = tracksVideo();
        $subCopy = $video->tracksMirrorPath(['0:5']);

        Process::fake(function (PendingProcess $process) use ($subCopy) {
            if (is_array($process->command) && $process->command[0] === 'ffprobe' && str_ends_with(end($process->command), $subCopy)) {
                return Process::result(errorOutput: 'End of file', exitCode: 1);
            }

            return Process::result();
        });

        dispatchPasses($video);

        // The broken copy is never uploaded to the mirror; the healthy audio copies still are.
        Process::assertDidntRun(fn (PendingProcess $p) => is_array($p->command) && $p->command[0] === 's5cmd' && str_contains(implode(' ', $p->command), $subCopy));
        Process::assertRanTimes(fn (PendingProcess $p) => is_array($p->command) && $p->command[0] === 's5cmd', 2);

        $pushed = Queue::pushed(EncodeSidecarTracksJob::class)->keyBy('pass');

        expect($pushed[audioPass($video, 0)]->tracksPath)->toBe($video->tracksMirrorPath(['0:1']))
            ->and($pushed[audioPass($video, 2)]->tracksPath)->toBe($video->tracksMirrorPath(['0:3']))
            ->and($pushed['subtitle']->tracksPath)->toBeNull()
            ->and($pushed['subtitle']->trackMap)->toBe([]);
    });
});

it('times every track from the copy exactly as from the source', function () {
    $dir = sys_get_temp_dir().'/nukevideo-tracks-'.Str::random(8);
    mkdir($dir);

    $probe = fn (string $file) => trim(Process::run(['ffprobe', '-v', 'error', '-select_streams', 'a:0',
        '-show_entries', 'stream=start_time,duration', '-of', 'csv=p=0', $file])->throw()->output());

    try {
        // Audio that opens half a second after the picture: the copy re-zeroed it when read plainly.
        // A second track that starts with the picture, copied in the same read to a file of its own.
        Process::timeout(120)->run(sprintf(
            'ffmpeg -hide_banner -v error -y -f lavfi -i testsrc=d=6:s=320x240:r=24 -itsoffset 0.5 -f lavfi -i sine=d=5.5 '
            .'-f lavfi -i sine=f=880:d=6 -map 0:v -map 1:a -map 2:a -c:v libx264 -preset ultrafast -c:a ac3 %s',
            escapeshellarg("{$dir}/source.mkv"),
        ))->throw();

        Process::timeout(120)->run(EncodeCommandBuilder::tracks("{$dir}/source.mkv", [
            "{$dir}/other.mka" => ['0:2'],
            "{$dir}/tracks.mka" => ['0:1'],
        ]))->throw();

        $stream = matrixStream(['audio_codec' => 'libopus', 'channels' => '2'], 'audio', ['index' => 1]);
        $inCopy = matrixStream(['audio_codec' => 'libopus', 'channels' => '2'], 'audio', ['index' => 0]);

        Process::timeout(120)->run(EncodeCommandBuilder::build(collect([$stream]), "{$dir}/source.mkv", [1 => "{$dir}/from-source.mp4"]))->throw();
        Process::timeout(120)->run(EncodeCommandBuilder::build(collect([$inCopy]), "{$dir}/tracks.mka", [1 => "{$dir}/from-copy.mp4"], keepTimestamps: true))->throw();

        expect($probe("{$dir}/from-copy.mp4"))->toBe($probe("{$dir}/from-source.mp4"))
            ->and((float) explode(',', $probe("{$dir}/from-copy.mp4"))[0])->toBeGreaterThan(0.4);
    } finally {
        File::deleteDirectory($dir);
    }
});

it('rejects a clusterless Matroska copy muxed from a cue-less subtitle track', function () {
    $dir = sys_get_temp_dir().'/nukevideo-empty-sub-'.Str::random(8);
    mkdir($dir);

    try {
        file_put_contents("{$dir}/empty.vtt", "WEBVTT\n\n");
        file_put_contents("{$dir}/nonempty.vtt", "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\nHello\n");

        Process::timeout(120)->run(EncodeCommandBuilder::tracks("{$dir}/empty.vtt", [
            "{$dir}/empty.mka" => ['0:0'],
        ]))->throw();

        Process::timeout(120)->run(EncodeCommandBuilder::tracks("{$dir}/nonempty.vtt", [
            "{$dir}/nonempty.mka" => ['0:0'],
        ]))->throw();

        $job = new PrepareVideoJob(1, 'uploads/film.mkv');
        $readable = fn (string $path) => (fn () => $this->isReadableTrackCopy($path, 'subtitle'))->call($job);

        expect($readable("{$dir}/empty.mka"))->toBeFalse()
            ->and($readable("{$dir}/nonempty.mka"))->toBeTrue();
    } finally {
        File::deleteDirectory($dir);
    }
});
