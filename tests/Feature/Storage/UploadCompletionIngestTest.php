<?php

/**
 * Completing a multipart upload starts its ingestion: the API is the one that asks S3 to assemble
 * the object, so it knows the upload is whole without waiting on a bucket notification — which
 * AWS S3, R2 and others cannot send to a URL at all.
 */

use App\DTOs\UploadMeta;
use App\Jobs\OnVideoUploaded;
use App\Models\Project;
use App\Models\User;
use App\Services\UppyS3Service;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();

    $user = User::factory()->create();
    $project = Project::factory()->for($user)->create();

    $this->key = 'tmp-videos/01M6HVRQ19K5AKWBY0Q7D3SKDM.mkv';
    $this->complete = '/api/s3/multipart/32767.4f404d6e/complete?key='.urlencode($this->key);
    $this->parts = ['parts' => [['PartNumber' => 1, 'ETag' => '"abc"']]];

    app(UppyS3Service::class)->storeUploadMeta($this->key, new UploadMeta(
        user: $user->ulid,
        project: $project->ulid,
        template: (string) str()->ulid(),
        filename: 'clip.mkv',
    ));

    $this->s3 = new MockHandler;
    config(['filesystems.disks.s3.handler' => $this->s3]);
    Storage::forgetDisk('s3');

    Sanctum::actingAs($user);
});

/** @return array{0: string, 1: int} what the job was built with */
function ingestArgs(OnVideoUploaded $job): array
{
    return (fn () => [$this->key, $this->size])->call($job);
}

it('starts ingesting the upload as soon as S3 has assembled it', function () {
    $this->s3->append(new Result(['Location' => 'https://bucket/'.$this->key]));
    $this->s3->append(new Result(['ContentLength' => 734003200]));

    $this->postJson($this->complete, $this->parts)
        ->assertOk()
        ->assertJsonPath('location', 'https://bucket/'.$this->key);

    Queue::assertPushed(OnVideoUploaded::class, fn ($job) => ingestArgs($job) === [$this->key, 734003200]);
});

it('starts nothing when S3 refuses to assemble the upload', function () {
    $this->s3->append(fn (CommandInterface $command) => new S3Exception('InvalidPart', $command, ['code' => 'InvalidPart']));

    $this->postJson($this->complete, $this->parts)->assertServerError();

    Queue::assertNotPushed(OnVideoUploaded::class);
});

it('still answers the client when the size cannot be read, leaving the upload to the sweep', function () {
    // The upload is complete on S3 whatever happens next; failing the request would only make
    // the client retry a completion S3 now answers with NoSuchUpload.
    $this->s3->append(new Result(['Location' => 'https://bucket/'.$this->key]));
    $this->s3->append(fn (CommandInterface $command) => new S3Exception('SlowDown', $command, ['code' => 'SlowDown']));

    $this->postJson($this->complete, $this->parts)->assertOk();

    Queue::assertNotPushed(OnVideoUploaded::class);
});
