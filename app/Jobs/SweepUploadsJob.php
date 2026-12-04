<?php

namespace App\Jobs;

use App\Http\Controllers\MyCustomUppyController;
use App\Models\Stream;
use App\Services\UppyS3Service;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Ulid;
use Throwable;

/**
 * Finds every finished upload that has not become a video (or a track) yet, and ingests it.
 *
 * Nothing else is guaranteed to: completing a multipart upload starts ingestion at once
 * ({@see MyCustomUppyController::completeMultipartUpload}), but a single presigned PUT never
 * comes back through the API, and a completion can succeed on S3 without the API getting to
 * start the ingestion (a dropped response, a failed size read). There is no bucket notification:
 * AWS S3, R2 and others cannot send one to a URL at all. A listing only ever shows whole objects
 * (a multipart upload appears when it is completed, a PUT when it has arrived), so whatever this
 * finds is ready to ingest, and ingesting twice is a no-op (unique `streams.path`), which is what
 * lets the two paths overlap freely.
 *
 * Every minute, on the API host's own queue: it used to be part of {@see PruneScratchJob}, every
 * half hour on `orchestration`, back when it only replayed lost bucket notifications: an upload
 * waited half an hour where a worker was deployed and forever where none was.
 *
 * It also reclaims what can never become a video: an upload whose metadata is gone (expired, or
 * the ingest consumed it and failed before a row existed), past a day.
 */
class SweepUploadsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const QUEUE = 'default';

    // The next minute's run is the retry.
    public $tries = 1;

    // One queued at a time: behind a backed-up `default` queue the scheduler would otherwise stack
    // a run per minute, each listing the whole folder. Expires on its own if a run dies holding it.
    public $uniqueFor = 600;

    /** Uploads that never became a video are the user's only copy, so reclaim them conservatively:
     *  a full day for any manual recovery. */
    private const UPLOAD_GRACE_SECONDS = 86400; // 24 h

    public function handle(UppyS3Service $uploads): void
    {
        $folder = (string) config('uppy-s3-multipart-upload.s3.bucket.folder');

        if ($folder === '') {
            return;
        }

        $keys = Storage::disk('s3')->files($folder);

        if ($keys === []) {
            return;
        }

        // An upload that ingested is its stream's `path` until cleanup, however long the video waits
        // in the queue. In chunks: every video still queued holds a key here, and one query over all
        // of them would pass MariaDB's 65,535 placeholders on a long enough backlog.
        $referenced = [];
        foreach (array_chunk($keys, 1000) as $chunk) {
            $referenced += array_flip(Stream::whereIn('path', $chunk)->pluck('path')->all());
        }

        foreach ($keys as $key) {
            if (isset($referenced[$key])) {
                continue;
            }

            // One key at a time: the listing is oldest first, so an object S3 fails to describe
            // would otherwise hold back every upload after it, run after run.
            try {
                $this->sweepKey($key, $uploads);
            } catch (Throwable $e) {
                Log::warning('Upload sweep skipped a key; the next run tries it again', ['key' => $key, 'error' => $e->getMessage()]);
            }
        }
    }

    private function sweepKey(string $key, UppyS3Service $uploads): void
    {
        $disk = Storage::disk('s3');

        if ($uploads->getUploadMeta($key)) {
            // Once per upload: a failure is the ingest's to report, not something to repeat every
            // minute for as long as the metadata lives. The size is read before the mark is set,
            // so a read that fails costs this run, not the upload's turn for the next two days.
            $mark = "reingest:{$key}";

            if (Cache::has($mark)) {
                return;
            }

            $size = (int) $disk->size($key);

            if (Cache::add($mark, 1, self::UPLOAD_GRACE_SECONDS * 2)) {
                OnVideoUploaded::dispatch($key, $size);
                Log::info('Ingesting a finished upload the sweep found', ['key' => $key]);
            }

            return;
        }

        $ulid = pathinfo($key, PATHINFO_FILENAME);

        if (! Str::isUlid($ulid) || $this->withinGrace($ulid)) {
            return;
        }

        if ($disk->delete($key)) {
            Log::info('Pruned orphaned upload', ['key' => $key]);
        }
    }

    /** True while an upload's ULID timestamp is younger than the grace window. */
    private function withinGrace(string $ulid): bool
    {
        try {
            $createdAt = Ulid::fromString($ulid)->getDateTime()->getTimestamp();
        } catch (Throwable) {
            return true; // unparseable timestamp — never delete on a guess
        }

        return $createdAt > now()->subSeconds(self::UPLOAD_GRACE_SECONDS)->getTimestamp();
    }
}
