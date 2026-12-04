<?php

namespace App\Services;

use App\Data\SetupStepData;
use App\Data\ValidationCheckData;
use App\Models\CdnDomain;
use App\Models\Node;
use App\Models\User;
use App\Settings\CdnSettings;
use App\Settings\CloudflareSettings;
use App\Settings\NodeSettings;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * What an installation still needs before it can take an upload and play it back, in the order an
 * administrator sets it up. Each step reads the same state the operation it unblocks checks
 * ({@see NodeService::deployBlockers()}, {@see CdnDomain::servable()}), so the list never says
 * ready while the operation would refuse.
 */
class SetupService
{
    private const STORAGE_CACHE = 'setup:storage';

    /** Long enough that opening the panel does not call the bucket every time. */
    private const STORAGE_CACHE_SECONDS = 600;

    /** The object the write check puts and removes again; outside the upload folder, so no sweep sees it. */
    private const PROBE_KEY = '.nukevideo/setup-check';

    public function __construct(
        private SshKeyService $sshKeys,
        private NodeSettings $nodeSettings,
        private CdnSettings $cdnSettings,
        private CloudflareSettings $cloudflare,
    ) {}

    /** @return list<SetupStepData> */
    public function steps(User $user): array
    {
        $storage = $this->storageFailure(Cache::remember(self::STORAGE_CACHE, self::STORAGE_CACHE_SECONDS, fn () => $this->runStorageChecks()));
        $primary = CdnDomain::primary();

        $hasWorker = Node::worker()->active()->exists();
        $hasChunkStore = $this->nodeSettings->chunkStore() !== null;

        $steps = [
            new SetupStepData('storage', $storage === null, $storage),
            new SetupStepData('ssh_key', $this->sshKeys->configured()),
            // Not a step of its own: the first worker created claims the chunk store with its own
            // address ({@see \App\Observers\NodeObserver::created()}). Only a fleet whose store host
            // was deleted has workers and no store, and then the worker step says so.
            new SetupStepData(
                'worker',
                $hasWorker && $hasChunkStore,
                $hasWorker && ! $hasChunkStore ? 'No chunk store: set its address under Environment on the Nodes page, then redeploy the workers.' : null,
            ),
            new SetupStepData('delivery', $this->cdnSettings->token_secret !== ''),
        ];

        // Certificates are issued through Cloudflare's DNS; a plain-HTTP installation (a
        // development stack) issues none and has no use for the token.
        if (Node::tls()) {
            $steps[] = new SetupStepData('cloudflare', $this->cloudflare->api_token !== '');
        }

        return [
            ...$steps,
            new SetupStepData('cdn_domain', $primary?->servable() ?? false, $primary && ! $primary->servable() ? $primary->certificate_error : null),
            new SetupStepData('proxy', Node::routable()->deployed()->exists()),
            new SetupStepData('template', $user->projects()->whereHas('templates', fn ($q) => $q->where('enabled', true))->exists()),
        ];
    }

    /**
     * Runs the storage checks now, and keeps the result for the checklist.
     *
     * @return list<ValidationCheckData>
     */
    public function checkStorage(): array
    {
        $checks = $this->runStorageChecks();
        Cache::put(self::STORAGE_CACHE, $checks, self::STORAGE_CACHE_SECONDS);

        return array_map(fn (array $check) => ValidationCheckData::from($check), $checks);
    }

    /**
     * What every upload needs from the bucket, asked of the bucket itself with the API's own
     * credentials: that it exists and answers, that these credentials may write to it (the
     * presigned upload URLs are signed with them), and that a browser may PUT to it and read back
     * the ETag a multipart upload completes with. Each answer is S3's own words on failure.
     *
     * Arrays, not Data objects, because the result is cached.
     *
     * @return list<array{key: string, label: string, status: string, output: string}>
     */
    private function runStorageChecks(): array
    {
        $client = Storage::disk('s3')->getClient();
        $bucket = (string) config('filesystems.disks.s3.bucket');
        // A check that hangs on an unreachable endpoint would hang the panel's home page with it.
        $http = ['@http' => ['connect_timeout' => 3, 'timeout' => 5]];

        try {
            $client->headBucket(['Bucket' => $bucket, ...$http]);
        } catch (Throwable $e) {
            // Nothing below can answer without the bucket.
            return [self::check('bucket', 'Bucket', 'error', "Bucket \"{$bucket}\" did not answer: ".self::reason($e))];
        }

        $checks = [self::check('bucket', 'Bucket', 'ok', "Bucket \"{$bucket}\" answers.")];

        try {
            $client->putObject(['Bucket' => $bucket, 'Key' => self::PROBE_KEY, 'Body' => 'ok', ...$http]);
            $client->deleteObject(['Bucket' => $bucket, 'Key' => self::PROBE_KEY, ...$http]);
            $checks[] = self::check('write', 'Write access', 'ok', 'These credentials can write to the bucket.');
        } catch (Throwable $e) {
            $checks[] = self::check('write', 'Write access', 'error', 'These credentials cannot write to the bucket, and uploads are signed with them: '.self::reason($e));
        }

        $checks[] = $this->corsCheck($client, $bucket, $http);

        return $checks;
    }

    private function corsCheck(S3Client $client, string $bucket, array $http): array
    {
        $origin = rtrim((string) config('app.url'), '/');

        try {
            $rules = $client->getBucketCors(['Bucket' => $bucket, ...$http])['CORSRules'] ?? [];
        } catch (S3Exception $e) {
            if ($e->getAwsErrorCode() === 'NoSuchCORSConfiguration') {
                return self::check('cors', 'CORS', 'error', "The bucket has no CORS rule, so browsers cannot upload to it. Allow PUT from {$origin} and expose the ETag header.");
            }

            // Some stores answer uploads correctly but cannot report their CORS: say so, not "broken".
            return self::check('cors', 'CORS', 'warning', 'The bucket did not report its CORS rules ('.self::reason($e)."). Make sure it allows PUT from {$origin} and exposes the ETag header.");
        } catch (Throwable $e) {
            return self::check('cors', 'CORS', 'warning', 'The bucket did not report its CORS rules: '.self::reason($e));
        }

        $allows = collect($rules)->first(function (array $rule) use ($origin) {
            $origins = $rule['AllowedOrigins'] ?? [];
            $methods = array_map('strtoupper', $rule['AllowedMethods'] ?? []);
            $exposed = array_map('strtolower', $rule['ExposeHeaders'] ?? []);

            return (in_array('*', $origins, true) || in_array($origin, $origins, true))
                && in_array('PUT', $methods, true)
                && in_array('etag', $exposed, true);
        });

        return $allows
            ? self::check('cors', 'CORS', 'ok', "Browsers at {$origin} can upload to the bucket.")
            : self::check('cors', 'CORS', 'error', "No CORS rule lets {$origin} PUT to the bucket and read the ETag header back. Add one, or uploads from the panel fail.");
    }

    /** The first failed check's message, or null when the bucket is ready. A warning is not a failure. */
    private function storageFailure(array $checks): ?string
    {
        foreach ($checks as $check) {
            if ($check['status'] === 'error') {
                return $check['output'];
            }
        }

        return null;
    }

    private static function check(string $key, string $label, string $status, string $output): array
    {
        return compact('key', 'label', 'status', 'output');
    }

    private static function reason(Throwable $e): string
    {
        return $e instanceof S3Exception
            ? ($e->getAwsErrorMessage() ?: $e->getAwsErrorCode() ?: $e->getStatusCode().' '.class_basename($e))
            : $e->getMessage();
    }
}
