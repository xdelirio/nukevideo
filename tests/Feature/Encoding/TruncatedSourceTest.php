<?php

use App\Jobs\EncodeSidecarTracksJob;
use App\Jobs\ProcessChunkJob;
use App\Models\Video;
use App\Services\EncodeCommandBuilder;
use App\Support\MediaDuration;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Process;

describe('reconnect flags', function () {
    it('makes ffmpeg reconnect when the source is a presigned URL', function () {
        $command = EncodeCommandBuilder::build(
            new Collection([matrixStream(['video_codec' => 'libx264'])]),
            'https://mirror.test/source.mkv?sig=x',
            [1 => '/tmp/out.mp4'],
            0.0,
            6.0,
        );

        expect($command)->toContain('-reconnect 1')
            ->and($command)->toContain('-reconnect_on_network_error 1')
            // A connection the peer never closes (a store gone behind a tunnel) blocked ffmpeg
            // forever, past the job's timeout and through its SIGTERM; bounded, it reconnects.
            ->and($command)->toContain('-rw_timeout 30000000')
            ->and(strpos($command, '-rw_timeout'))->toBeLessThan(strpos($command, '-i '))
            // Before -i, or ffmpeg applies them to nothing.
            ->and(strpos($command, '-reconnect 1'))->toBeLessThan(strpos($command, '-i '));
    });

    it('leaves a local source alone', function () {
        $command = EncodeCommandBuilder::build(
            new Collection([matrixStream(['video_codec' => 'libx264'])]),
            '/scratch/source.mkv',
            [1 => '/tmp/out.mp4'],
        );

        expect($command)->not->toContain('-reconnect');
    });

    it('seeks earlier and trims on the output when a seek pre-roll is requested', function () {
        $command = EncodeCommandBuilder::build(
            new Collection([matrixStream(['video_codec' => 'libx264'])]),
            '/scratch/source.mkv',
            [1 => '/tmp/out.mp4'],
            9743.367,
            9750.257,
            seekPreroll: 2.0,
        );

        expect($command)
            ->toContain('-ss 9741.367000 -i "/scratch/source.mkv"')
            ->toContain('-ss 2.000000 -t 6.890000 -fps_mode passthrough')
            ->not->toContain('-to ');
    });

    it('clamps the seek pre-roll to the chunk start and skips it at zero', function () {
        $early = EncodeCommandBuilder::build(
            new Collection([matrixStream(['video_codec' => 'libx264'])]),
            '/scratch/source.mkv',
            [1 => '/tmp/out.mp4'],
            0.5,
            10.5,
            seekPreroll: 2.0,
        );
        $zero = EncodeCommandBuilder::build(
            new Collection([matrixStream(['video_codec' => 'libx264'])]),
            '/scratch/source.mkv',
            [1 => '/tmp/out.mp4'],
            0.0,
            10.0,
            seekPreroll: 2.0,
        );

        expect($early)
            ->toContain('-ss 0.000000 -i "/scratch/source.mkv"')
            ->toContain('-ss 0.500000 -t 10.000000')
            ->and($zero)
            ->toContain('-ss 0.000000 -to 10.000000 -i "/scratch/source.mkv"')
            ->not->toContain('-t 10.000000');
    });
});

describe('truncation guard', function () {
    it('flags an output that stops short of the expected duration', function () {
        Process::fake(['*ffprobe*' => Process::result("106.853000\n")]);

        expect(MediaDuration::truncated('/tmp/audio.mp4', 6831.0))->toBe(106.853);
    });

    it('accepts the rounding a real encode drifts by', function () {
        Process::fake(['*ffprobe*' => Process::result("6830.1\n")]);

        expect(MediaDuration::truncated('/tmp/audio.mp4', 6831.0))->toBeNull();
    });

    it('stays out of the way when the duration is unknown', function () {
        Process::fake(['*ffprobe*' => Process::result(output: '', errorOutput: 'boom', exitCode: 1)]);

        expect(MediaDuration::truncated('/tmp/audio.mp4', 6831.0))->toBeNull()
            ->and(MediaDuration::truncated('/tmp/audio.mp4', 0.0))->toBeNull();
    });
});

describe('audio reference duration', function () {
    $video = fn (float $duration) => (new Video)->forceFill(['duration' => $duration]);

    it('measures a track against its own end, not the container', function () use ($video) {
        // The container runs to the longest track: subtitles or a second audio track outliving
        // this one would otherwise make a complete encode look 55s short.
        $stream = matrixStream([], 'audio', ['index' => 1, 'source_end' => 6684.6]);

        expect(EncodeSidecarTracksJob::expectedSeconds($stream, $video(6740.4)))->toBe(6684.6);
    });

    it('falls back to the container for a source probed before per-track ends existed', function () use ($video) {
        expect(EncodeSidecarTracksJob::expectedSeconds(matrixStream([], 'audio', ['index' => 1]), $video(6740.4)))
            ->toBe(6740.4)
            ->and(EncodeSidecarTracksJob::expectedSeconds(matrixStream([], 'audio', ['index' => 1, 'source_end' => null]), $video(6740.4)))
            ->toBe(6740.4);
    });
});

describe('chunk shortfall recovery', function () {
    it('retries with seek pre-roll when the tail still holds decodable frames', function () {
        $video = (new Video)->forceFill(['id' => 1, 'ulid' => '01TESTVIDEO000000000000001', 'duration' => 100.0]);
        $stream = matrixStream(['video_codec' => 'libx264'], meta: ['index' => 0]);
        $stream->id = 42;

        $durationReads = 0;
        $ffmpegCommands = [];

        Process::fake(function (PendingProcess $process) use (&$durationReads, &$ffmpegCommands) {
            $cmd = is_array($process->command) ? implode(' ', $process->command) : $process->command;

            if (str_contains($cmd, 'format=duration')) {
                return Process::result(++$durationReads === 1 ? "5.321989\n" : "6.890000\n");
            }

            if (str_contains($cmd, 'format=start_time')) {
                return Process::result("0.000000\n");
            }

            if (str_contains($cmd, 'frame=best_effort_timestamp_time')) {
                return Process::result("9749.000000\n9749.017000\n");
            }

            if (str_contains($cmd, 'ffmpeg')) {
                $ffmpegCommands[] = $cmd;

                return Process::result();
            }

            return Process::result();
        });

        $job = new ProcessChunkJob($stream->id, 'mirror/src.mkv', 967, 9743.367, 9750.257);

        $ok = (fn () => $this->assertWindowEncoded($stream, 'http://mirror.test/src.mkv', '/tmp/chunk.part', $video, collect(), 6.89))->call($job);

        expect($ok)->toBeTrue()
            ->and($ffmpegCommands)->toHaveCount(1)
            ->and($ffmpegCommands[0])->toContain('-ss 9741.367000 -i ')
            ->and($ffmpegCommands[0])->toContain('-ss 2.000000 -t 6.890000');
    });

    it('goes straight to EOF gap-fill when the tail holds zero decodable frames', function () {
        $video = (new Video)->forceFill(['id' => 1, 'ulid' => '01TESTVIDEO000000000000002', 'duration' => 100.0]);
        $stream = matrixStream(['video_codec' => 'libx264'], meta: ['index' => 0]);
        $stream->id = 43;

        $durationReads = 0;
        $ffmpegCommands = [];

        Process::fake(function (PendingProcess $process) use (&$durationReads, &$ffmpegCommands) {
            $cmd = is_array($process->command) ? implode(' ', $process->command) : $process->command;

            if (str_contains($cmd, 'format=duration')) {
                return Process::result(++$durationReads === 1 ? "2.043708\n" : "3.152000\n");
            }

            if (str_contains($cmd, 'format=start_time')) {
                return Process::result("0.000000\n");
            }

            if (str_contains($cmd, 'frame=best_effort_timestamp_time')) {
                return Process::result("6296.248000\n6296.290000\n");
            }

            if (str_contains($cmd, 'stream=r_frame_rate,time_base')) {
                return Process::result("24000/1001,1/24000\n");
            }

            if (str_contains($cmd, 'ffmpeg')) {
                $ffmpegCommands[] = $cmd;

                return Process::result();
            }

            return Process::result();
        });

        $job = new ProcessChunkJob($stream->id, 'mirror/src.mkv', 393, 6294.288, 6297.440);

        $ok = (fn () => $this->assertWindowEncoded($stream, 'http://mirror.test/src.mkv', '/tmp/chunk.part', $video, collect(), 3.152))->call($job);

        expect($ok)->toBeTrue()
            ->and($ffmpegCommands)->toHaveCount(1)
            ->and($ffmpegCommands[0])->toContain('fps=24000/1001,tpad=stop_mode=clone:stop_duration=3.152000')
            ->and($ffmpegCommands[0])->toContain('-t 3.152000');
    });

    it('fails immediately without pre-roll or gap-fill when the tail probe cannot reach the source', function () {
        $video = (new Video)->forceFill(['id' => 1, 'ulid' => '01TESTVIDEO000000000000003', 'duration' => 100.0]);
        $stream = matrixStream(['video_codec' => 'libx264'], meta: ['index' => 0]);
        $stream->id = 44;

        $ffmpegRan = false;

        Process::fake(function (PendingProcess $process) use (&$ffmpegRan) {
            $cmd = is_array($process->command) ? implode(' ', $process->command) : $process->command;

            if (str_contains($cmd, 'format=duration')) {
                return Process::result("2.043708\n");
            }

            if (str_contains($cmd, 'format=start_time')) {
                return Process::result("0.000000\n");
            }

            if (str_contains($cmd, 'frame=best_effort_timestamp_time')) {
                return Process::result(errorOutput: 'connection refused', exitCode: 1);
            }

            if (str_contains($cmd, 'ffmpeg')) {
                $ffmpegRan = true;
            }

            return Process::result();
        });

        $job = new ProcessChunkJob($stream->id, 'mirror/src.mkv', 393, 6294.288, 6297.440);

        expect(fn () => (fn () => $this->assertWindowEncoded($stream, 'http://mirror.test/src.mkv', '/tmp/chunk.part', $video, collect(), 3.152))->call($job))
            ->toThrow(RuntimeException::class, 'source read truncated')
            ->and($ffmpegRan)->toBeFalse();
    });
});
