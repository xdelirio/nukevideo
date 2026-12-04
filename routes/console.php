<?php

use App\Jobs\PruneScratchJob;
use App\Jobs\PushEdgeConfigJob;
use App\Jobs\RefreshGeoIpJob;
use App\Jobs\SweepUploadsJob;
use App\Jobs\SyncCdnDnsJob;
use Illuminate\Support\Facades\Schedule;

Schedule::command('videos:dispatch')->everyFiveSeconds()->withoutOverlapping(1);
Schedule::command('videos:reap')->everyMinute()->withoutOverlapping(10);
Schedule::command('videos:prune')->everyThirtyMinutes();

// No-op until a proxy node is deployed.
Schedule::command('nodes:probe')->everyMinute()->withoutOverlapping(1);

// The CDN domains' DNS is reconciled on every change to the fleet; this is the backstop for a run
// Cloudflare refused, and for a record somebody edited by hand. No-op without a token.
Schedule::call(fn () => SyncCdnDnsJob::trigger())->name('cdn:dns')->everyFifteenMinutes();

// No-op until a CDN domain needs a certificate. Hourly, so a domain that has none — one whose
// issuance failed and was fixed — gets it within the hour; a renewal has a third of the
// certificate's lifetime as its margin.
Schedule::command('cdn:certificates')->hourly();

// Every proxy handed its edge config again: a push a node missed — down, or unreachable at the
// time — is otherwise only repaired by its next deploy, and a renewed certificate it never got
// expires on it. A reload keeps every connection, so a push that changes nothing costs nothing.
Schedule::job(new PushEdgeConfigJob)->name('cdn:edge-config')->daily();

// job_batches rows otherwise grow forever. Keep a week so PrepareVideoJob's redelivery guard
// (batch looked up by name) comfortably outlives any retry window.
Schedule::command('queue:prune-batches --hours=168 --unfinished=168 --cancelled=168')->daily();

// Reclaim local scratch + the shared chunk store left by failed/deleted/orphaned videos
// (the success path cleans up immediately; this is the backstop). Runs on a worker, via the queue
// EVERY worker drains: `video-processing` is the CPU transcode queue, which an all-GPU fleet has
// no consumer for — the job piled up there unnoticed instead of ever running.
Schedule::job(new PruneScratchJob, 'orchestration')->everyThirtyMinutes();

// Ingests a finished upload its completion did not: a single presigned PUT, which never comes back
// through the API, or a completion whose ingestion could not be started. On the API host's own
// queue, so it runs whether or not a worker is deployed; a minute is the longest it waits.
Schedule::job(new SweepUploadsJob, SweepUploadsJob::QUEUE)->everyMinute();

// No-op unless a MaxMind key is set. Queued rather than run here: the country database has to
// land on the disk of the container that ingests bandwidth, which is not the scheduler's. Weekly
// keeps it current; a container that starts without one asks for it from the ingest itself.
Schedule::job(new RefreshGeoIpJob, RefreshGeoIpJob::QUEUE)->weekly();
