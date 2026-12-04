<?php

/**
 * Matroska sources without Cues read linearly on every chunk seek; the preparation gives them an
 * index before they are mirrored. Real files for the detection and the rebuild, fakes for the
 * wiring into the source fetch.
 */

use App\Jobs\PrepareVideoJob;
use App\Models\Project;
use App\Support\SeekIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/** A two-minute Matroska with a Spanish second audio track; piped, so the muxer writes no Cues. */
function matroskaSource(bool $indexed): string
{
    $path = sys_get_temp_dir().'/nukevideo-cues-'.($indexed ? 'indexed' : 'missing').'.mkv';

    $command = 'ffmpeg -hide_banner -v error -y -f lavfi -i testsrc2=s=320x180:r=25 '
        .'-f lavfi -i sine=f=440 -f lavfi -i sine=f=880 -t 120 -map 0 -map 1 -map 2 '
        .'-c:v libx264 -preset ultrafast -g 50 -b:v 800k -c:a aac -metadata:s:a:1 language=spa';

    Process::timeout(120)->run($indexed
        ? sprintf('%s %s', $command, escapeshellarg($path))
        : sprintf('%s -f matroska - > %s', $command, escapeshellarg($path)))->throw();

    return $path;
}

describe('on real files', function () {
    it('tells a source without Cues from one with them', function () {
        $missing = matroskaSource(indexed: false);
        $indexed = matroskaSource(indexed: true);

        try {
            expect(SeekIndex::missing($missing))->toBeTrue()
                ->and(SeekIndex::missing($indexed))->toBeFalse();
        } finally {
            @unlink($missing);
            @unlink($indexed);
        }
    });

    it('rebuilds the index in place and keeps every stream where it was', function () {
        $path = matroskaSource(indexed: false);
        $streams = fn () => Process::run(['ffprobe', '-v', 'error', '-show_entries',
            'stream=index,codec_type,codec_name:stream_tags=language', '-of', 'csv=p=0', $path])->output();
        $before = $streams();

        try {
            expect(SeekIndex::rebuild($path, 120, fn () => null))->toBeTrue()
                ->and(SeekIndex::missing($path))->toBeFalse()
                // Recorded stream indexes and languages point into this file on a retry.
                ->and($streams())->toBe($before)->toContain('spa')
                ->and(file_exists(preg_replace('/\.mkv$/', '.reindex.mkv', $path)))->toBeFalse();
        } finally {
            @unlink($path);
        }
    });

    it('only looks at Matroska', function () {
        expect(SeekIndex::applies('/scratch/original.mkv'))->toBeTrue()
            ->and(SeekIndex::applies('/scratch/original.WEBM'))->toBeTrue()
            ->and(SeekIndex::applies('/scratch/original.mp4'))->toBeFalse();
    });

    it('stays out of the way of a file it cannot read', function () {
        expect(SeekIndex::missing('/nonexistent/original.mkv'))->toBeFalse();
    });

    it('gives up on a rewrite that outruns its timeout, and leaves the file as it was', function () {
        // A FIFO nobody writes to: mkvmerge blocks opening it, as on a stalled disk.
        $path = sys_get_temp_dir().'/nukevideo-cues-stalled.mkv';
        @unlink($path);
        posix_mkfifo($path, 0600);
        $startedAt = microtime(true);

        try {
            expect(SeekIndex::rebuild($path, 1, fn () => null))->toBeFalse()
                ->and(microtime(true) - $startedAt)->toBeLessThan(10)
                ->and(filetype($path))->toBe('fifo');
        } finally {
            @unlink($path);
        }
    });
});

it('answers false rather than throwing when the probe itself fails', function () {
    $path = sys_get_temp_dir().'/nukevideo-cues-probe.mkv';
    file_put_contents($path, 'x');
    Process::fake(fn () => throw new RuntimeException('The process exceeded the timeout of 300 seconds.'));

    try {
        expect(SeekIndex::missing($path))->toBeFalse();
    } finally {
        @unlink($path);
    }
});

describe('source fetch', function () {
    beforeEach(function () {
        Storage::fake('s3');
        Storage::fake('chunks');
    });

    /**
     * Fakes a fetch of a 1000-byte local copy whose seek reads `$bytesRead`. Past half the file it
     * counts as unindexed, until mkvmerge rewrites it into a file those bytes no longer cover.
     */
    function fakeFetch(string $localPath, int $bytesRead): void
    {
        Process::fake([
            '*s5cmd*' => function (PendingProcess $process) use ($localPath) {
                if (! file_exists($localPath)) {
                    @mkdir(dirname($localPath), 0777, true);
                    file_put_contents($localPath, str_repeat('x', 1000));
                }

                return Process::result();
            },
            '*ffmpeg*' => Process::result(errorOutput: "Statistics: {$bytesRead} bytes read, 3 seeks"),
            '*ffprobe*' => Process::result("0,h264,video\n"),
            '*mkvmerge*' => function (PendingProcess $process) {
                $output = $process->command[array_search('-o', $process->command, true) + 1];
                file_put_contents($output, str_repeat('x', 100_000));

                return Process::result();
            },
        ]);
    }

    function fetchMatroska(PrepareVideoJob $job, $video): string
    {
        $mirrorPath = $video->sourceMirrorPath('mkv');
        $localPath = Storage::disk('local')->path($mirrorPath);

        try {
            (fn () => $this->ensureLocalSource($video, $mirrorPath, $localPath))->call($job);
        } finally {
            @unlink($localPath);
        }

        return $mirrorPath;
    }

    it('reindexes a first fetch before it is mirrored', function () {
        $video = projectVideo(Project::factory()->create(), status: 'running');
        Storage::disk('s3')->put('uploads/original.mkv', 'x');
        fakeFetch(Storage::disk('local')->path($video->sourceMirrorPath('mkv')), bytesRead: 5000);
        Log::spy();

        fetchMatroska(new PrepareVideoJob($video->id, 'uploads/original.mkv'), $video);

        Process::assertRanTimes(fn (PendingProcess $p) => $p->command[0] === 'mkvmerge', 1);
        Process::assertRanTimes(fn (PendingProcess $p) => $p->command[0] === 's5cmd' && str_starts_with(end($p->command), 's3://'), 1);
        Log::shouldHaveReceived('info')->with('Source reindexed', Mockery::type('array'));
    });

    it('replaces a mirror written without an index, which a retry would otherwise reuse', function () {
        $video = projectVideo(Project::factory()->create(), status: 'running');
        $mirrorPath = $video->sourceMirrorPath('mkv');
        Storage::disk('chunks')->put($mirrorPath, 'x');
        fakeFetch(Storage::disk('local')->path($mirrorPath), bytesRead: 5000);

        fetchMatroska(new PrepareVideoJob($video->id, 'uploads/original.mkv'), $video);

        Process::assertRanTimes(fn (PendingProcess $p) => $p->command[0] === 's5cmd' && str_starts_with(end($p->command), 's3://'), 1);
    });

    it('leaves an indexed mirror alone', function () {
        $video = projectVideo(Project::factory()->create(), status: 'running');
        $mirrorPath = $video->sourceMirrorPath('mkv');
        Storage::disk('chunks')->put($mirrorPath, 'x');
        fakeFetch(Storage::disk('local')->path($mirrorPath), bytesRead: 40);

        fetchMatroska(new PrepareVideoJob($video->id, 'uploads/original.mkv'), $video);

        Process::assertRan(fn (PendingProcess $p) => $p->command[0] === 'ffmpeg');
        Process::assertNotRan(fn (PendingProcess $p) => $p->command[0] === 'mkvmerge');
        Process::assertRanTimes(fn (PendingProcess $p) => $p->command[0] === 's5cmd' && str_starts_with(end($p->command), 's3://'), 0);
    });
});
