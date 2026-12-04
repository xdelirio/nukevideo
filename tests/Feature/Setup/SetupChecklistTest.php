<?php

/**
 * The setup checklist is what tells an administrator of a fresh install what is still missing, so
 * each step must read exactly the state its operation checks, and the storage check must answer
 * in S3's own words. Admin only: it describes the whole installation.
 */

use App\Models\CdnDomain;
use App\Models\Node;
use App\Models\Project;
use App\Models\Template;
use App\Models\User;
use App\Services\ApiTokenService;
use App\Settings\AppSettings;
use App\Settings\CdnSettings;
use App\Settings\CloudflareSettings;
use App\Settings\NodeSettings;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['is_admin' => true]);
    $this->project = Project::factory()->for($this->admin)->create();

    $this->s3 = new MockHandler;
    config(['filesystems.disks.s3.handler' => $this->s3, 'app.url' => 'https://video.example.com']);
    Storage::forgetDisk('s3');

    $this->s3Error = fn (string $code, int $status = 400) => fn (CommandInterface $command) => new S3Exception($code, $command, ['code' => $code, 'message' => "{$code} from S3"]);

    // The answers of a bucket that is ready: it exists, takes a write and a delete, and lets the
    // panel's origin PUT and read the ETag back.
    $this->readyBucket = function (array $origins = ['https://video.example.com']) {
        $this->s3->append(
            new Result([]),
            new Result([]),
            new Result([]),
            new Result(['CORSRules' => [['AllowedOrigins' => $origins, 'AllowedMethods' => ['GET', 'PUT'], 'ExposeHeaders' => ['ETag']]]]),
        );
    };

    $this->steps = fn () => collect($this->getJson('/api/setup-checklist')->assertOk()->json('data'))->keyBy('key');

    Sanctum::actingAs($this->admin);
});

it('lists every step as missing on a fresh install, storage with the bucket\'s own words', function () {
    AppSettings::fake(['ssh_private_key' => '', 'ssh_public_key' => '', 'ssh_fingerprint' => '']);
    app(CdnSettings::class)->fill(['token_secret' => ''])->save();
    $this->s3->append(($this->s3Error)('NoSuchBucket'));

    $steps = ($this->steps)();

    expect($steps->pluck('done')->unique()->all())->toBe([false])
        ->and($steps->keys()->all())->toBe(['storage', 'ssh_key', 'worker', 'delivery', 'cloudflare', 'cdn_domain', 'proxy', 'template'])
        ->and($steps['storage']['detail'])->toContain('NoSuchBucket from S3');
});

it('marks every step done on an installation that can upload and play back', function () {
    ($this->readyBucket)();
    AppSettings::fake(['ssh_private_key' => 'PRIVATE', 'ssh_public_key' => 'ssh-ed25519 AAAA nukevideo', 'ssh_fingerprint' => 'ff']);
    app(NodeSettings::class)->fill(['chunk_store_address' => '10.0.0.20'])->save();
    app(CdnSettings::class)->fill(['token_secret' => 'secret'])->save();
    app(CloudflareSettings::class)->fill(['api_token' => 'cf-token'])->save();
    Node::create(['name' => 'w1', 'user' => 'root', 'ip_address' => '10.0.0.20', 'type' => 'worker', 'is_active' => true]);
    Node::create(['name' => 'p1', 'user' => 'root', 'ip_address' => '203.0.113.5', 'type' => 'proxy', 'is_active' => true, 'last_healthy_at' => now()]);
    CdnDomain::create(['hostname' => 'cdn.example.com', 'is_primary' => true])
        ->forceFill(['certificate' => 'CERT', 'private_key' => 'KEY'])->save();
    Template::create(['name' => 'Default', 'project_id' => $this->project->id, 'user_id' => $this->admin->id, 'query' => ['outputs' => []], 'enabled' => true]);

    expect(($this->steps)()->where('done', false)->keys()->all())->toBe([]);
});

it('counts the chunk store in with the first worker, which claims it', function () {
    ($this->readyBucket)();
    app(NodeSettings::class)->fill(['chunk_store_address' => ''])->save();

    Node::create(['name' => 'w1', 'user' => 'root', 'ip_address' => '10.0.0.20', 'type' => 'worker', 'is_active' => true]);

    expect(($this->steps)()['worker'])->toMatchArray(['done' => true, 'detail' => null])
        ->and(app(NodeSettings::class)->refresh()->chunk_store_address)->toBe('10.0.0.20');
});

it('says so when the workers have lost their chunk store', function () {
    ($this->readyBucket)();
    Node::create(['name' => 'w1', 'user' => 'root', 'ip_address' => '10.0.0.20', 'type' => 'worker', 'is_active' => true]);
    // The node that hosted it was deleted, which clears the address.
    app(NodeSettings::class)->fill(['chunk_store_address' => ''])->save();

    expect(($this->steps)()['worker'])->toMatchArray(['done' => false])
        ->and(($this->steps)()['worker']['detail'])->toContain('No chunk store');
});

it('says why the primary domain is not served yet', function () {
    ($this->readyBucket)();
    CdnDomain::create(['hostname' => 'cdn.example.com', 'is_primary' => true])
        ->forceFill(['certificate_error' => 'DNS challenge failed'])->save();

    expect(($this->steps)()['cdn_domain'])->toMatchArray(['done' => false, 'detail' => 'DNS challenge failed']);
});

it('checks the bucket now, and keeps the answer for the checklist', function () {
    ($this->readyBucket)();

    $checks = $this->postJson('/api/setup-checklist/storage-check')->assertOk()->json('data');

    expect(collect($checks)->pluck('status', 'key')->all())->toBe(['bucket' => 'ok', 'write' => 'ok', 'cors' => 'ok']);

    // Nothing more is queued on the mock: a second call to the bucket would fail the request.
    expect(($this->steps)()['storage']['done'])->toBeTrue()
        ->and($this->s3->count())->toBe(0);
});

it('accepts a CORS rule open to every origin', function () {
    ($this->readyBucket)(['*']);

    expect($this->postJson('/api/setup-checklist/storage-check')->json('data.2.status'))->toBe('ok');
});

it('fails CORS when no rule lets the panel PUT and read the ETag', function (array $answer) {
    $this->s3->append(new Result([]), new Result([]), new Result([]), $answer[0] ?? ($this->s3Error)('NoSuchCORSConfiguration'));

    expect($this->postJson('/api/setup-checklist/storage-check')->json('data.2'))->toMatchArray(['key' => 'cors', 'status' => 'error']);
})->with([
    'no CORS at all' => [[]],
    'a rule for another site' => [[new Result(['CORSRules' => [['AllowedOrigins' => ['https://other.example'], 'AllowedMethods' => ['PUT'], 'ExposeHeaders' => ['ETag']]]])]],
    'a rule that hides the ETag' => [[new Result(['CORSRules' => [['AllowedOrigins' => ['*'], 'AllowedMethods' => ['PUT']]]])]],
]);

it('warns rather than fails when the store cannot report its CORS', function () {
    $this->s3->append(new Result([]), new Result([]), new Result([]), ($this->s3Error)('NotImplemented'));

    $cors = $this->postJson('/api/setup-checklist/storage-check')->json('data.2');

    expect($cors['status'])->toBe('warning');
    // A warning is not a missing step: uploads may well work.
    expect(($this->steps)()['storage']['done'])->toBeTrue();
});

it('stops at the bucket when the bucket does not answer', function () {
    $this->s3->append(($this->s3Error)('AccessDenied', 403));

    $checks = $this->postJson('/api/setup-checklist/storage-check')->json('data');

    expect($checks)->toHaveCount(1)
        ->and($checks[0])->toMatchArray(['key' => 'bucket', 'status' => 'error'])
        ->and($checks[0]['output'])->toContain('AccessDenied from S3');
});

it('reports credentials that can read but not write', function () {
    $this->s3->append(new Result([]), ($this->s3Error)('AccessDenied', 403), new Result(['CORSRules' => []]));

    expect($this->postJson('/api/setup-checklist/storage-check')->json('data.1'))->toMatchArray(['key' => 'write', 'status' => 'error']);
});

it('leaves out the Cloudflare step on a plain-HTTP installation', function () {
    app()->detectEnvironment(fn () => 'local');
    config(['app.url' => 'http://nukevideo.localhost']);
    ($this->readyBucket)();

    expect(($this->steps)()->has('cloudflare'))->toBeFalse();
});

it('is for administrators only', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/setup-checklist')->assertForbidden();
    $this->postJson('/api/setup-checklist/storage-check')->assertForbidden();
});

it('refuses a project API key, even one whose owner is an admin', function () {
    $token = app(ApiTokenService::class)->regenerateProjectKey($this->project)->plainTextToken;
    app('auth')->forgetGuards();

    $this->withToken($token)->getJson('/api/setup-checklist')->assertForbidden();
});

it('leaves the first-run setup endpoint where the setup screen calls it', function () {
    // GET /api/setup is the public first-admin screen's; the checklist once took its path and
    // the screen read the checklist instead.
    $this->getJson('/api/setup')->assertOk()->assertExactJson(['data' => ['required' => false]]);
});
