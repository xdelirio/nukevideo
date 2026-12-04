<?php

use App\Jobs\EncodeSidecarTracksJob;
use App\Jobs\PackageVideoJob;
use App\Models\Project;
use App\Models\Template;
use App\Models\User;
use App\Models\Video;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function failedVideo(array $attributes = []): Video
{
    $user = User::factory()->create();
    $project = Project::factory()->for($user)->create();

    $template = Template::create([
        'name' => 'Template',
        'query' => [],
        'user_id' => $user->id,
        'project_id' => $project->id,
    ]);

    $video = Video::create([
        'user_id' => $user->id,
        'project_id' => $project->id,
        'template_id' => $template->id,
        'name' => 'Clip',
        'duration' => 600,
        'aspect_ratio' => '16:9',
        'status' => 'failed',
        ...$attributes,
    ]);

    $video->streams()->create(['path' => originalPath($video), 'type' => 'original', 'meta' => []]);
    $video->streams()->create([
        'path' => "{$video->ulid}/video/rendition.mp4",
        'type' => 'video',
        'meta' => [],
        'error_log' => 'chunk 4 blew up',
    ]);
    $video->outputs()->create(['status' => 'failed']);

    Storage::disk('s3')->put(originalPath($video), 'x');

    return $video;
}

/** The upload key PrepareVideoJob would pull from when the internal mirror is gone. */
function originalPath(Video $video): string
{
    return "tmp-videos/{$video->ulid}.mkv";
}

beforeEach(function () {
    Storage::fake('s3');
    Storage::fake('chunks');
    // Chunk progress is a Redis hash the command has to drop; no Redis in CI.
    Redis::shouldReceive('del')->andReturn(1);
});

describe('videos:retry', function () {
    it('requeues a failed video and clears what the failed run left behind', function () {
        $video = failedVideo();

        $this->artisan('videos:retry', ['video' => [$video->id]])->assertSuccessful();

        expect($video->fresh()->status)->toBe('pending')
            ->and($video->fresh()->last_heartbeat_at)->toBeNull()
            ->and($video->streams()->whereNotNull('error_log')->count())->toBe(0)
            ->and($video->outputs()->where('status', 'pending')->count())->toBe(1);
    });

    it('accepts a ULID as well as an id', function () {
        $video = failedVideo();

        $this->artisan('videos:retry', ['video' => [$video->ulid]])->assertSuccessful();

        expect($video->fresh()->status)->toBe('pending');
    });

    it('refuses a video that is not failed', function () {
        $video = failedVideo(['status' => 'completed']);

        $this->artisan('videos:retry', ['video' => [$video->id]])->assertFailed();

        expect($video->fresh()->status)->toBe('completed');
    });

    it('refuses when the source is gone from both the mirror and S3', function () {
        $video = failedVideo();
        Storage::disk('s3')->delete(originalPath($video));

        // A retry would re-download nothing and die 20 minutes later.
        $this->artisan('videos:retry', ['video' => [$video->id]])->assertFailed();

        expect($video->fresh()->status)->toBe('failed');
    });

    it('retries off the internal mirror when the upload is already gone', function () {
        $video = failedVideo();
        Storage::disk('s3')->delete(originalPath($video));
        Storage::disk('chunks')->put($video->sourceMirrorPath('mkv'), 'x');

        $this->artisan('videos:retry', ['video' => [$video->id]])->assertSuccessful();

        expect($video->fresh()->status)->toBe('pending');
    });

    it('refuses while an encode batch is still unfinished', function () {
        $video = failedVideo();

        DB::table('job_batches')->insert([
            'id' => 'batch-1',
            'name' => "encode video {$video->id} video-processing-intel",
            'total_jobs' => 10,
            'pending_jobs' => 3,
            'failed_jobs' => 0,
            'failed_job_ids' => '[]',
            'created_at' => now()->timestamp,
        ]);

        $this->artisan('videos:retry', ['video' => [$video->id]])->assertFailed();

        expect($video->fresh()->status)->toBe('failed');
    });

    it('refuses while a cancelled batch still has jobs finishing inside ffmpeg', function () {
        // Cancelling stamps finished_at, but only stops the jobs not yet started; one already
        // encoding would upload into the retry, or fail it.
        $video = failedVideo();

        DB::table('job_batches')->insert([
            'id' => 'batch-1',
            'name' => "encode video {$video->id} video-processing",
            'total_jobs' => 10,
            'pending_jobs' => 3,
            'failed_jobs' => 1,
            'failed_job_ids' => '[]',
            'created_at' => now()->timestamp,
            'cancelled_at' => now()->timestamp,
            'finished_at' => now()->timestamp,
        ]);

        $this->artisan('videos:retry', ['video' => [$video->id]])->assertFailed();

        expect($video->fresh()->status)->toBe('failed');
    });

    it('retries once the cancelled batch has settled every job', function (int $pending, int $cancelledSecondsAgo) {
        $video = failedVideo();

        DB::table('job_batches')->insert([
            'id' => 'batch-1',
            'name' => "encode video {$video->id} video-processing",
            'total_jobs' => 10,
            'pending_jobs' => $pending,
            'failed_jobs' => 1,
            'failed_job_ids' => '[]',
            'created_at' => now()->subSeconds($cancelledSecondsAgo)->timestamp,
            'cancelled_at' => now()->subSeconds($cancelledSecondsAgo)->timestamp,
            'finished_at' => now()->subSeconds($cancelledSecondsAgo)->timestamp,
        ]);

        $this->artisan('videos:retry', ['video' => [$video->id]])->assertSuccessful();

        expect($video->fresh()->status)->toBe('pending');
    })->with([
        'every job settled' => [1, 5],
        // A worker killed mid-job never settles its count; past a job's lifetime it cannot block.
        'jobs out, but longer ago than any job can live' => [3, 7200],
    ]);

    it('refuses while the failed run\'s audio and subtitle pass is still encoding', function () {
        // In no batch, so only its unique lock says it is running; failing late it failed the
        // retry, and while it holds the lock the retry's own pass would never be dispatched.
        $video = failedVideo();
        $audio = $video->streams()->create(['path' => "{$video->ulid}/audio/a.mp4", 'type' => 'audio', 'meta' => []]);
        $lock = Cache::lock(UniqueLock::getKey(new EncodeSidecarTracksJob($video->id, '', EncodeSidecarTracksJob::passKey($audio))), 60);
        $lock->get();

        $this->artisan('videos:retry', ['video' => [$video->id]])->assertFailed();
        expect($video->fresh()->status)->toBe('failed');

        $lock->release();

        $this->artisan('videos:retry', ['video' => [$video->id]])->assertSuccessful();
        expect($video->fresh()->status)->toBe('pending');
    });

    it('clears the finished batch of the run that failed, which would block fan-out', function () {
        $video = failedVideo();

        DB::table('job_batches')->insert([
            'id' => 'batch-1',
            'name' => "encode video {$video->id} video-processing-intel",
            'total_jobs' => 10,
            'pending_jobs' => 0,
            'failed_jobs' => 1,
            'failed_job_ids' => '[]',
            'created_at' => now()->timestamp,
            'cancelled_at' => now()->timestamp,
            'finished_at' => now()->timestamp,
        ]);

        $this->artisan('videos:retry', ['video' => [$video->id]])->assertSuccessful();

        // PrepareVideoJob reads any such row as "fan-out already ran" and plans nothing.
        expect($video->fresh()->status)->toBe('pending')
            ->and(DB::table('job_batches')->where('name', 'like', "encode video {$video->id} %")->count())->toBe(0);
    });

    it('leaves another video\'s batches alone', function () {
        $video = failedVideo();
        $other = failedVideo();

        DB::table('job_batches')->insert([
            'id' => 'batch-other',
            'name' => "encode video {$other->id} video-processing-intel",
            'total_jobs' => 10,
            'pending_jobs' => 0,
            'failed_jobs' => 0,
            'failed_job_ids' => '[]',
            'created_at' => now()->timestamp,
            'finished_at' => now()->timestamp,
        ]);

        $this->artisan('videos:retry', ['video' => [$video->id]])->assertSuccessful();

        expect(DB::table('job_batches')->where('id', 'batch-other')->count())->toBe(1);
    });

    it('drops derived streams and outputs with --reprobe so the source is probed again', function () {
        $video = failedVideo();

        $this->artisan('videos:retry', ['video' => [$video->id], '--reprobe' => true])->assertSuccessful();

        // What PrepareVideoJob checks before re-running CreateVideoStreamsService.
        expect($video->streams()->where('type', '!=', 'original')->count())->toBe(0)
            ->and($video->streams()->where('type', 'original')->count())->toBe(1)
            ->and($video->outputs()->count())->toBe(0);
    });

    it('reclaims the old renditions, segments and manifests when it re-probes', function () {
        $video = failedVideo();
        $rendition = $video->streams()->where('type', 'video')->first();
        $output = $video->outputs()->first();

        // A partial run had already synced these before the failure. The re-probe mints new
        // ULIDs, so nothing will ever point at them again, and the video row lives on — the
        // prefix wipe a video delete performs never comes. Only the observers can reclaim them,
        // and a mass delete on the relation would have skipped them silently.
        $disk = Storage::disk('s3');
        $disk->put($rendition->storedPath($video), 'mp4');
        $disk->put("{$rendition->segmentsPath($video)}/init.mp4", 'seg');
        $disk->put($output->manifestPath('dash'), 'mpd');
        $disk->put($output->manifestPath('hls', 480), 'm3u8');
        $disk->put($video->playPrefix().'/other.mpd', 'keep');

        $this->artisan('videos:retry', ['video' => [$video->id], '--reprobe' => true])->assertSuccessful();

        $disk->assertMissing($rendition->storedPath($video));
        $disk->assertMissing("{$rendition->segmentsPath($video)}/init.mp4");
        $disk->assertMissing($output->manifestPath('dash'));
        $disk->assertMissing($output->manifestPath('hls', 480));
        $disk->assertExists($video->playPrefix().'/other.mpd');
        $disk->assertExists(originalPath($video));
    });

    it('clears what the old streams staged on the mirror when it re-probes, but keeps the source', function () {
        $video = failedVideo();
        $rendition = $video->streams()->where('type', 'video')->first();
        $mirror = Storage::disk('chunks');
        $mirror->put($video->chunkKey($rendition, 0), 'chunk');
        $mirror->put("{$video->finalDir()}/subtitle/old.vtt", 'vtt');
        $mirror->put($video->sourceMirrorPath('mkv'), 'source');

        $this->artisan('videos:retry', ['video' => [$video->id], '--reprobe' => true])->assertSuccessful();

        $mirror->assertMissing($video->chunkKey($rendition, 0));
        $mirror->assertMissing("{$video->finalDir()}/subtitle/old.vtt");
        $mirror->assertExists($video->sourceMirrorPath('mkv'));
    });

    it('keeps the staged chunks on a plain retry, so it is a cache hit', function () {
        $video = failedVideo();
        $rendition = $video->streams()->where('type', 'video')->first();
        Storage::disk('chunks')->put($video->chunkKey($rendition, 0), 'chunk');

        $this->artisan('videos:retry', ['video' => [$video->id]])->assertSuccessful();

        Storage::disk('chunks')->assertExists($video->chunkKey($rendition, 0));
    });

    it('changes nothing with --dry-run', function () {
        $video = failedVideo();

        DB::table('job_batches')->insert([
            'id' => 'batch-1',
            'name' => "encode video {$video->id} video-processing-intel",
            'total_jobs' => 10,
            'pending_jobs' => 0,
            'failed_jobs' => 1,
            'failed_job_ids' => '[]',
            'created_at' => now()->timestamp,
            'finished_at' => now()->timestamp,
        ]);

        $this->artisan('videos:retry', ['video' => [$video->id], '--dry-run' => true])->assertSuccessful();

        expect($video->fresh()->status)->toBe('failed')
            ->and($video->streams()->whereNotNull('error_log')->count())->toBe(1)
            ->and(DB::table('job_batches')->count())->toBe(1);
    });

    it('reports an unknown video instead of failing silently', function () {
        $this->artisan('videos:retry', ['video' => ['01ZZZZZZZZZZZZZZZZZZZZZZZZ']])->assertFailed();
    });
});

describe('a failed run that is not finished yet', function () {
    it('waits while its package job holds the lock, which would drop the retry\'s own', function () {
        $video = failedVideo();
        $lock = Cache::lock(UniqueLock::getKey(new PackageVideoJob($video->id)), 60);
        $lock->get();

        $this->artisan('videos:retry', ['video' => [$video->id]])->assertFailed();
        expect($video->fresh()->status)->toBe('failed');

        $lock->release();
        $this->artisan('videos:retry', ['video' => [$video->id]])->assertSuccessful();
        expect($video->fresh()->status)->toBe('pending');
    });

    it('waits while it still reports progress, and retries once it has gone quiet', function () {
        $video = failedVideo(['last_heartbeat_at' => now()->subMinute()]);

        $this->artisan('videos:retry', ['video' => [$video->id]])->assertFailed();
        expect($video->fresh()->status)->toBe('failed');

        $video->forceFill(['last_heartbeat_at' => now()->subMinutes(7)])->save();
        $this->artisan('videos:retry', ['video' => [$video->id]])->assertSuccessful();
        expect($video->fresh()->status)->toBe('pending');
    });
});
