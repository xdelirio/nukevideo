<?php

/**
 * The sweep is what ingests an upload nothing else announced: a single presigned PUT never comes
 * back through the API, and nothing on the bucket announces it. It must find those within a
 * minute, on the API host, and never ingest anything twice.
 */

use App\DTOs\UploadMeta;
use App\Jobs\OnVideoUploaded;
use App\Jobs\SweepUploadsJob;
use App\Models\Project;
use App\Models\User;
use App\Services\UppyS3Service;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    Storage::fake('s3');

    $user = User::factory()->create();
    $this->project = Project::factory()->for($user)->create();

    $this->upload = function (string $contents = 'video'): string {
        $key = 'tmp-videos/'.Str::ulid().'.mkv';
        Storage::disk('s3')->put($key, $contents);

        app(UppyS3Service::class)->storeUploadMeta($key, new UploadMeta(
            user: $this->project->user->ulid,
            project: $this->project->ulid,
            template: (string) Str::ulid(),
            filename: 'clip.mkv',
        ));

        return $key;
    };

    $this->sweep = fn () => app(SweepUploadsJob::class)->handle(app(UppyS3Service::class));
});

it('ingests a finished upload nothing announced, with its size', function () {
    $key = ($this->upload)('twelve bytes');

    ($this->sweep)();

    Queue::assertPushed(OnVideoUploaded::class, fn ($job) => (fn () => [$this->key, $this->size])->call($job) === [$key, 12]);
});

it('leaves an upload that already became a video alone', function () {
    $key = ($this->upload)();
    projectVideo($this->project)->streams()->create(['type' => 'original', 'path' => $key, 'meta' => []]);

    ($this->sweep)();

    Queue::assertNotPushed(OnVideoUploaded::class);
});

it('never deletes the source of a video still waiting in the queue, however old', function () {
    // A backlog of weeks: the upload is far past the grace window and its metadata was forgotten
    // when the video was created. Only the stream pointing at it says it is anyone's.
    $key = 'tmp-videos/'.Str::ulid(now()->subDays(30)).'.mkv';
    Storage::disk('s3')->put($key, 'video');
    projectVideo($this->project, status: 'pending')->streams()->create(['type' => 'original', 'path' => $key, 'meta' => []]);

    ($this->sweep)();

    expect(Storage::disk('s3')->exists($key))->toBeTrue();
    Queue::assertNotPushed(OnVideoUploaded::class);
});

it('reclaims an upload that never became a video, once it is past a day', function () {
    $old = 'tmp-videos/'.Str::ulid(now()->subDays(2)).'.mkv';
    $recent = 'tmp-videos/'.Str::ulid(now()->subHours(2)).'.mkv';
    Storage::disk('s3')->put($old, 'video');
    Storage::disk('s3')->put($recent, 'video');

    ($this->sweep)();

    expect(Storage::disk('s3')->exists($old))->toBeFalse()
        ->and(Storage::disk('s3')->exists($recent))->toBeTrue();
});

it('carries on past an upload it cannot read, and tries that one again on the next run', function () {
    // The listing is in key order, oldest upload first: one object S3 fails to describe used to
    // abort the run, holding back every upload after it, and to lock its own retry for two days.
    $s3 = new MockHandler;
    config(['filesystems.disks.s3.handler' => $s3]);
    Storage::forgetDisk('s3');

    [$first, $second] = ['tmp-videos/'.Str::ulid(now()->subMinutes(2)).'.mkv', 'tmp-videos/'.Str::ulid().'.mkv'];
    foreach ([$first, $second] as $key) {
        app(UppyS3Service::class)->storeUploadMeta($key, new UploadMeta(
            user: $this->project->user->ulid, project: $this->project->ulid, template: (string) Str::ulid(), filename: 'clip.mkv',
        ));
    }

    $listing = new Result(['Contents' => [['Key' => $first], ['Key' => $second]], 'IsTruncated' => false]);
    $s3->append(
        $listing,
        fn (CommandInterface $command) => new S3Exception('InternalError', $command, ['code' => 'InternalError']),
        new Result(['ContentLength' => 7]),
    );

    ($this->sweep)();

    Queue::assertPushed(OnVideoUploaded::class, 1);
    Queue::assertPushed(OnVideoUploaded::class, fn ($job) => (fn () => $this->key)->call($job) === $second);

    $s3->append($listing, new Result(['ContentLength' => 5]));

    ($this->sweep)();

    Queue::assertPushed(OnVideoUploaded::class, fn ($job) => (fn () => [$this->key, $this->size])->call($job) === [$first, 5]);
    expect($s3->count())->toBe(0);
});

it('starts an upload once, not on every run while its ingestion is under way', function () {
    ($this->upload)();

    ($this->sweep)();
    ($this->sweep)();

    Queue::assertPushed(OnVideoUploaded::class, 1);
});

it('runs every minute on the API host queue, whether or not a worker is deployed', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->description, SweepUploadsJob::class));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and(SweepUploadsJob::QUEUE)->toBe('default');
});
