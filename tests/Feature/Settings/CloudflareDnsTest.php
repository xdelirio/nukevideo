<?php

/**
 * Every CDN domain points at every proxy viewers should reach, in Cloudflare: one address record
 * per node under each domain, reconciled whenever the fleet changes. The token lives in the
 * settings, encrypted, and is never handed back; the zone is found among those the token can see.
 *
 * The one thing it must never do is rewrite a record it did not create.
 */

use App\Jobs\PushEdgeConfigJob;
use App\Jobs\SyncCdnDnsJob;
use App\Models\CdnDomain;
use App\Models\Node;
use App\Models\User;
use App\Services\CloudflareDns;
use App\Services\NodeService;
use App\Services\SSHService;
use App\Settings\AppSettings;
use App\Settings\CdnSettings;
use App\Settings\CloudflareSettings;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

const CF = 'https://api.cloudflare.com/client/v4';

function cloudflareProxy(array $attributes = []): Node
{
    return Node::create([
        'name' => 'edge-'.uniqid(),
        'ip_address' => '203.0.113.10',
        'user' => 'root',
        'type' => 'proxy',
        'is_active' => true,
        'last_healthy_at' => now(),
        ...$attributes,
    ]);
}

/**
 * A domain the edges can serve, created without Cloudflare listening: what it sends on creation
 * is not under test.
 */
function cloudflareDomain(string $hostname = 'cdn.example.com', array $attributes = []): CdnDomain
{
    $token = app(CloudflareSettings::class)->api_token;
    CloudflareSettings::fake(['api_token' => '', 'proxied' => app(CloudflareSettings::class)->proxied]);
    $domain = CdnDomain::create(['hostname' => $hostname, ...$attributes]);
    $domain->forceFill(['certificate' => 'PEM', 'private_key' => 'KEY'])->saveQuietly();
    CloudflareSettings::fake(['api_token' => $token, 'proxied' => app(CloudflareSettings::class)->proxied]);

    return $domain->fresh();
}

/** Fakes the zone list and the records found under the hostname; everything else succeeds. */
function fakeCloudflare(array $records = [], array $zones = [['id' => 'zone1', 'name' => 'example.com']]): void
{
    Http::fake([
        CF.'/zones?*' => Http::response(['success' => true, 'result' => $zones, 'result_info' => ['total_pages' => 1]]),
        CF.'/zones/*/dns_records?*' => Http::response(['success' => true, 'result' => $records]),
        CF.'/zones/*/dns_records*' => Http::response(['success' => true, 'result' => ['id' => 'new']]),
    ]);
}

function cloudflareRecord(array $attributes = []): array
{
    return [
        'id' => 'rec1',
        'type' => 'A',
        'name' => 'cdn.example.com',
        'content' => '203.0.113.10',
        'proxied' => false,
        'ttl' => 60,
        'comment' => CloudflareDns::COMMENT,
        ...$attributes,
    ];
}

function writesToCloudflare(): array
{
    return collect(Http::recorded())
        ->map(fn ($pair) => $pair[0])
        ->filter(fn (Request $r) => $r->method() !== 'GET')
        ->map(fn (Request $r) => $r->method().' '.str_replace(CF, '', $r->url()))
        ->values()->all();
}

beforeEach(function () {
    CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => false]);
});

describe('syncing a domain', function () {
    it('creates one DNS-only record per proxy, marked as ours', function () {
        cloudflareProxy();
        cloudflareProxy(['ip_address' => '198.51.100.20']);
        $domain = cloudflareDomain();
        fakeCloudflare();

        expect(app(CloudflareDns::class)->syncAll())
            ->toBe(['cdn.example.com → 203.0.113.10, 198.51.100.20 (DNS only): 2 created.']);

        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === CF.'/zones/zone1/dns_records'
            && $r->hasHeader('Authorization', 'Bearer cf-token')
            && $r->data() === [
                'type' => 'A',
                'name' => 'cdn.example.com',
                'content' => '203.0.113.10',
                'ttl' => 60,
                'proxied' => false,
                'comment' => CloudflareDns::COMMENT,
            ]);
        expect(writesToCloudflare())->toBe(['POST /zones/zone1/dns_records', 'POST /zones/zone1/dns_records']);
    });

    it('points every domain at the same proxies', function () {
        cloudflareProxy();
        cloudflareDomain('cdn.example.com');
        cloudflareDomain('cdn.example.org');
        fakeCloudflare(zones: [['id' => 'com', 'name' => 'example.com'], ['id' => 'org', 'name' => 'example.org']]);

        app(CloudflareDns::class)->syncAll();

        expect(writesToCloudflare())->toBe(['POST /zones/com/dns_records', 'POST /zones/org/dns_records']);
    });

    it('creates them proxied when the installation says so, and AAAA for an IPv6 node', function () {
        CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => true]);
        cloudflareProxy(['ip_address' => '2606:4700:4700::1111']);
        cloudflareDomain();
        fakeCloudflare();

        app(CloudflareDns::class)->syncAll();

        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r['type'] === 'AAAA' && $r['proxied'] === true && $r['ttl'] === 1);
    });

    it('lets a domain answer for itself, whatever the installation says', function (bool $installation, ?bool $domain, bool $expected) {
        CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => $installation]);
        cloudflareProxy();
        cloudflareDomain(attributes: ['cloudflare_proxied' => $domain]);
        fakeCloudflare();

        app(CloudflareDns::class)->syncAll();

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['proxied'] === $expected);
    })->with([
        'proxied on a DNS-only fleet' => [false, true, true],
        'DNS only on a proxied fleet' => [true, false, false],
        'no answer follows the fleet' => [true, null, true],
    ]);

    it('leaves records that already say the same alone', function () {
        cloudflareProxy();
        cloudflareDomain();
        fakeCloudflare([cloudflareRecord()]);

        expect(app(CloudflareDns::class)->syncAll())->toBe(['cdn.example.com → 203.0.113.10 (DNS only): already up to date.'])
            ->and(writesToCloudflare())->toBe([]);
    });

    it('removes the records of nodes that left, and rewrites one whose mode changed', function () {
        cloudflareProxy();
        cloudflareDomain();
        fakeCloudflare([
            cloudflareRecord(['proxied' => true, 'ttl' => 1]),
            cloudflareRecord(['id' => 'gone', 'content' => '198.51.100.7']),
        ]);

        expect(app(CloudflareDns::class)->syncAll()[0])->toContain('1 updated, 1 removed')
            ->and(writesToCloudflare())->toBe(['PUT /zones/zone1/dns_records/rec1', 'DELETE /zones/zone1/dns_records/gone']);
    });

    it('takes a drained, switched off or silent node out, and a deployed one back in', function () {
        $node = cloudflareProxy();
        $other = cloudflareProxy(['ip_address' => '198.51.100.20']);
        cloudflareDomain();

        fakeCloudflare([cloudflareRecord(), cloudflareRecord(['id' => 'other', 'content' => '198.51.100.20'])]);
        Queue::fake([PushEdgeConfigJob::class]);
        $node->update(['is_draining' => true]);
        Queue::assertPushed(PushEdgeConfigJob::class);
        // What that push ends with.
        app(CloudflareDns::class)->syncAll();

        expect(writesToCloudflare())->toBe(['DELETE /zones/zone1/dns_records/rec1']);
    });

    it('publishes the new address before it removes the old one', function () {
        // The only proxy moved: deleting first would leave the name with no record at all, which
        // resolvers cache as "no such address" for the zone's negative TTL.
        cloudflareProxy(['ip_address' => '198.51.100.20']);
        cloudflareDomain();
        fakeCloudflare([cloudflareRecord()]);

        app(CloudflareDns::class)->syncAll();

        expect(writesToCloudflare())->toBe(['POST /zones/zone1/dns_records', 'DELETE /zones/zone1/dns_records/rec1']);
    });

    it('leaves a domain the edges cannot serve yet where it points', function () {
        cloudflareProxy();
        cloudflareDomain()->forceFill(['certificate' => null])->saveQuietly();
        fakeCloudflare([cloudflareRecord(['content' => '198.51.100.99'])]);

        expect(app(CloudflareDns::class)->syncAll())->toBe(['cdn.example.com: waiting for its certificate, records left as they are.'])
            ->and(writesToCloudflare())->toBe([]);
    });

    it('runs one sync at a time, and says so rather than racing another', function () {
        cloudflareProxy();
        cloudflareDomain();
        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('block')->andThrow(new LockTimeoutException);
        Cache::shouldReceive('lock')->with('cdn:dns', Mockery::any())->andReturn($lock);

        expect(app(CloudflareDns::class)->syncAll())->toBe(['Another DNS sync ran for over 30 seconds; the next run, within 15 minutes, brings the records in line.']);
    });

    it('keeps a hand-made record while a serving proxy is on a private address, for the operator to point', function () {
        cloudflareProxy();
        cloudflareProxy(['ip_address' => '10.0.0.5', 'name' => 'lan']);
        cloudflareDomain();
        fakeCloudflare([cloudflareRecord(['id' => 'nat', 'content' => '203.0.113.7', 'comment' => null])]);

        expect(app(CloudflareDns::class)->syncAll()[1])->toContain('1 created')->toContain('taken for a proxy you point by hand')
            ->and(writesToCloudflare())->toBe(['POST /zones/zone1/dns_records']);
    });

    it('publishes one record for proxies sharing a host', function () {
        cloudflareProxy();
        cloudflareProxy(['name' => 'edge-b']);
        cloudflareDomain();
        fakeCloudflare();

        expect(app(CloudflareDns::class)->syncAll()[0])->toContain('1 created')
            ->and(writesToCloudflare())->toBe(['POST /zones/zone1/dns_records']);
    });

    it('never empties a name when there is no proxy to point at', function () {
        cloudflareDomain();
        fakeCloudflare([cloudflareRecord()]);

        expect(app(CloudflareDns::class)->syncAll()[0])->toContain('no proxy to point at')
            ->and(writesToCloudflare())->toBe([]);
    });

    it('refuses to overwrite a record it did not create', function (array $record) {
        cloudflareProxy();
        cloudflareDomain();
        fakeCloudflare([cloudflareRecord($record)]);

        expect(app(CloudflareDns::class)->syncAll()[0])->toContain('NukeVideo did not create it')
            ->and(writesToCloudflare())->toBe([]);
    })->with([
        'no comment' => [['comment' => null, 'content' => '198.51.100.7']],
        'an edited comment' => [['comment' => 'Managed by NukeVideo (do not touch)', 'content' => '198.51.100.7']],
        'a CNAME to somewhere else' => [['comment' => null, 'type' => 'CNAME', 'content' => 'other.example.net']],
    ]);

    it('counts a hand-made record that points at a proxy as that proxy\'s, without adopting it', function () {
        cloudflareProxy();
        cloudflareProxy(['ip_address' => '198.51.100.20']);
        cloudflareDomain();
        fakeCloudflare([cloudflareRecord(['comment' => null])]);

        app(CloudflareDns::class)->syncAll();

        // Only the other proxy's is created; the hand-made one is neither doubled nor deleted.
        expect(writesToCloudflare())->toBe(['POST /zones/zone1/dns_records']);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['content'] === '198.51.100.20');
    });

    it('leaves a hand-made record for a proxy that stopped serving, and keeps the rest of the name in line', function () {
        cloudflareProxy();
        cloudflareProxy(['ip_address' => '198.51.100.20', 'is_draining' => true]);
        cloudflareDomain();
        fakeCloudflare([cloudflareRecord(['id' => 'hand', 'content' => '198.51.100.20', 'comment' => null])]);

        expect(app(CloudflareDns::class)->syncAll()[0])->toContain('1 created')->toContain('198.51.100.20, a proxy that is not serving')
            ->and(writesToCloudflare())->toBe(['POST /zones/zone1/dns_records']);
    });

    it('compares an IPv6 record as an address, not as the text it was typed in', function () {
        // Cloudflare hands an AAAA back in its shortest form.
        cloudflareProxy(['ip_address' => '2606:4700:0000:0000:0000:0000:0000:1111']);
        cloudflareDomain();
        fakeCloudflare([cloudflareRecord(['type' => 'AAAA', 'content' => '2606:4700::1111'])]);

        expect(app(CloudflareDns::class)->syncAll()[0])->toContain('already up to date')
            ->and(writesToCloudflare())->toBe([]);
    });

    it('reads every page of records rather than trusting the name filter', function () {
        cloudflareProxy();
        cloudflareDomain();
        Http::fake([
            CF.'/zones?*' => Http::response(['success' => true, 'result' => [['id' => 'zone1', 'name' => 'example.com']]]),
            CF.'/zones/zone1/dns_records?*page=1' => Http::response([
                'success' => true,
                'result' => [cloudflareRecord(['id' => 'other', 'name' => 'www.example.com', 'comment' => null])],
                'result_info' => ['total_pages' => 2],
            ]),
            CF.'/zones/zone1/dns_records?*page=2' => Http::response([
                'success' => true,
                'result' => [cloudflareRecord(['comment' => null, 'content' => '198.51.100.7'])],
                'result_info' => ['total_pages' => 2],
            ]),
        ]);

        expect(app(CloudflareDns::class)->syncAll()[0])->toContain('NukeVideo did not create it');
    });

    it('picks the longest zone the hostname ends with', function () {
        cloudflareProxy();
        cloudflareDomain('cdn.eu.example.com');
        fakeCloudflare(zones: [
            ['id' => 'apex', 'name' => 'example.com'],
            ['id' => 'eu', 'name' => 'eu.example.com'],
            // A suffix of the string but not of the name: must never match.
            ['id' => 'trap', 'name' => 'ample.com'],
        ]);

        app(CloudflareDns::class)->syncAll();

        expect(writesToCloudflare())->toBe(['POST /zones/eu/dns_records']);
    });

    it('skips, saying why, what it cannot publish', function () {
        cloudflareProxy(['ip_address' => '10.0.0.5']);
        cloudflareProxy();
        cloudflareDomain('cdn.other.org');
        fakeCloudflare();

        $lines = app(CloudflareDns::class)->syncAll();
        expect($lines[0])->toContain('10.0.0.5 is not a public address')
            ->and($lines[1])->toContain('no Cloudflare zone this token can see')
            ->and(writesToCloudflare())->toBe([]);
    });

    it('does nothing at all without a token or without a domain', function () {
        cloudflareProxy();
        Http::fake();

        expect(app(CloudflareDns::class)->syncAll())->toBe([]);

        cloudflareDomain();
        CloudflareSettings::fake(['api_token' => '', 'proxied' => false]);
        expect(app(CloudflareDns::class)->syncAll())->toBe([]);

        Http::assertNothingSent();
    });

    it('reports Cloudflare\'s own reason for one domain and goes on with the next', function () {
        cloudflareProxy();
        cloudflareDomain('cdn.example.com');
        cloudflareDomain('cdn.example.org');
        Http::fake([
            CF.'/zones?*' => Http::response(['success' => true, 'result' => [['id' => 'com', 'name' => 'example.com'], ['id' => 'org', 'name' => 'example.org']]]),
            CF.'/zones/com/*' => Http::response(['success' => false, 'errors' => [['code' => 10000, 'message' => 'Authentication error']]], 403),
            CF.'/zones/org/dns_records?*' => Http::response(['success' => true, 'result' => []]),
            CF.'/zones/org/dns_records' => Http::response(['success' => true, 'result' => ['id' => 'new']]),
        ]);

        $lines = app(CloudflareDns::class)->syncAll();

        expect($lines[0])->toContain('Authentication error')
            ->and($lines[1])->toContain('1 created');
    });
});

describe('the deploy', function () {
    beforeEach(function () {
        AppSettings::fake(['ssh_private_key' => 'PRIVATE', 'ssh_public_key' => 'ssh-ed25519 AAAA nukevideo', 'ssh_fingerprint' => 'ff']);
        CdnSettings::fake(['token_secret' => 'abcd']);
        config(['nuke.registry' => 'registry.test']);
    });

    it('points the domains at a proxy once its first deploy is up', function () {
        // Never deployed: the deploy itself is what puts it in the serving set.
        $node = cloudflareProxy(['last_healthy_at' => null]);
        cloudflareDomain();
        fakeCloudflare();
        Queue::fake([PushEdgeConfigJob::class]);
        $this->mock(SSHService::class)->shouldReceive('run')->andReturn('');

        expect(app(CloudflareDns::class)->syncAll()[0])->toContain('no proxy to point at');

        app(NodeService::class)->runFullDeploy($node, fn () => null, disks: []);
        Queue::assertPushed(PushEdgeConfigJob::class);

        // What that push ends with.
        expect(app(CloudflareDns::class)->syncAll()[0])->toContain('cdn.example.com → 203.0.113.10 (DNS only): 1 created.');
    });

    it('hands every edge its current config after each proxy deploy', function () {
        // The others learn this proxy's private address, new or changed; this one gets back what
        // was pushed to it while its deploy, which read its files when it started, overwrote it.
        Queue::fake();
        $node = cloudflareProxy(['private_address' => '10.1.0.5', 'last_healthy_at' => null]);
        fakeCloudflare();
        $this->mock(SSHService::class)->shouldReceive('run')->andReturn('');

        app(NodeService::class)->runFullDeploy($node, fn () => null, disks: []);
        Queue::assertPushed(PushEdgeConfigJob::class, 1);

        // A private address changed in the panel waits for the deploy that makes the edge listen
        // on it, or for whatever push comes first.
        (new UniqueLock(app(CacheRepository::class)))->release(new PushEdgeConfigJob);
        $node->fresh()->update(['private_address' => '10.1.0.6']);
        Queue::assertPushed(PushEdgeConfigJob::class, 1);

        app(NodeService::class)->runFullDeploy($node->fresh(), fn () => null, disks: []);
        Queue::assertPushed(PushEdgeConfigJob::class, 2);
    });

    it('does not let an answer from a proxy\'s old address put it back at a new one', function () {
        // The probe, or a deploy, read the node before its address was edited.
        $node = cloudflareProxy();
        $stale = Node::find($node->id);
        $node->update(['ip_address' => '198.51.100.30']);

        $stale->markHealthy();
        expect($node->fresh()->last_healthy_at)->toBeNull();

        // Nor a later save of a model that answered before the edit: the deploy saves its own
        // minutes after marking it healthy.
        $deploying = cloudflareProxy(['ip_address' => '198.51.100.40', 'name' => 'edge-c']);
        $deploying->markHealthy();
        Node::find($deploying->id)->update(['ip_address' => '198.51.100.41']);
        $deploying->update(['is_active' => true, 'name' => 'edge-c2']);

        expect($deploying->fresh()->last_healthy_at)->toBeNull();
    });

    it('takes a proxy given a new address out of the DNS until its edge answers there', function () {
        $node = cloudflareProxy();
        $other = cloudflareProxy(['ip_address' => '198.51.100.20']);
        cloudflareDomain();
        fakeCloudflare([cloudflareRecord(), cloudflareRecord(['id' => 'other', 'content' => '198.51.100.20'])]);

        $node->update(['ip_address' => '198.51.100.30']);

        // The old record goes, and nothing is published for an address with nothing on it yet.
        expect($node->fresh()->last_healthy_at)->toBeNull()
            ->and(writesToCloudflare())->toBe(['DELETE /zones/zone1/dns_records/rec1']);
    });

    it('leaves a worker out of it', function () {
        cloudflareDomain();
        Http::fake();
        $this->mock(SSHService::class)->shouldReceive('run')->once()->andReturn('');

        app(NodeService::class)->runFullDeploy(
            cloudflareProxy(['type' => 'worker', 'ip_address' => '203.0.113.20']),
            fn () => null,
        );

        Http::assertNothingSent();
    });
});

describe('a domain that goes away', function () {
    it('takes its own records with it, and only those', function () {
        $domain = cloudflareDomain();
        fakeCloudflare([
            cloudflareRecord(),
            cloudflareRecord(['id' => 'theirs', 'type' => 'AAAA', 'content' => '2001:db8::1', 'comment' => null]),
        ]);

        $domain->delete();

        expect(writesToCloudflare())->toBe(['DELETE /zones/zone1/dns_records/rec1']);
    });

    it('has the edges drop it when it had a certificate, and nothing to tell them when it had none', function () {
        Queue::fake();
        Http::fake([CF.'/*' => Http::response(['success' => true, 'result' => [], 'result_info' => ['total_pages' => 1]])]);
        $certified = cloudflareDomain();
        $pending = cloudflareDomain('pending.example.com');
        $pending->forceFill(['certificate' => null, 'private_key' => null])->saveQuietly();

        $pending->delete();
        Queue::assertNotPushed(PushEdgeConfigJob::class);
        $certified->delete();
        Queue::assertPushed(PushEdgeConfigJob::class, 1);
    });

    it('is deleted all the same when Cloudflare is down', function () {
        $domain = cloudflareDomain();
        Http::fake([CF.'/*' => Http::response('', 500)]);

        $domain->delete();

        expect(CdnDomain::find($domain->id))->toBeNull();
    });
});

describe('what triggers a sync', function () {
    it('is a proxy moving, switching off, draining or going, and a domain changing its mode — nothing else', function () {
        Queue::fake();
        $node = cloudflareProxy();
        $domain = cloudflareDomain();
        Queue::assertNotPushed(SyncCdnDnsJob::class);

        $node->update(['name' => 'renamed']);
        // A certificate stored is not a reason: the issuance points the DNS itself, after the
        // edges have it — a sync queued here could run before they do.
        $domain->forceFill(['certificate' => 'PEM2', 'certificate_expires_at' => now()->addDays(90)])->save();
        $domain->forceFill(['certificate_error' => 'x'])->save();
        $domain->promote();
        cloudflareProxy(['type' => 'worker', 'ip_address' => '203.0.113.30'])->update(['is_draining' => true]);
        Queue::assertNotPushed(SyncCdnDnsJob::class);

        // Unique until it starts: released between steps, so each one is seen on its own. Leaving
        // the ring is a push to the edges, which ends with the sync ({@see PushEdgeConfigJob}).
        $counts = [SyncCdnDnsJob::class => 0, PushEdgeConfigJob::class => 0];
        foreach ([
            [PushEdgeConfigJob::class, fn () => $node->update(['is_draining' => true])],
            [PushEdgeConfigJob::class, fn () => $node->update(['is_active' => false])],
            [SyncCdnDnsJob::class, fn () => $node->update(['ip_address' => '198.51.100.40'])],
            [SyncCdnDnsJob::class, fn () => $domain->update(['cloudflare_proxied' => true])],
            [PushEdgeConfigJob::class, fn () => $node->delete()],
        ] as [$job, $change]) {
            (new UniqueLock(app(CacheRepository::class)))->release(new SyncCdnDnsJob);
            (new UniqueLock(app(CacheRepository::class)))->release(new PushEdgeConfigJob);
            $change();
            $counts[$job]++;
            Queue::assertPushed(SyncCdnDnsJob::class, $counts[SyncCdnDnsJob::class]);
            Queue::assertPushed(PushEdgeConfigJob::class, $counts[PushEdgeConfigJob::class]);
        }
    });
});

describe('the settings', function () {
    beforeEach(function () {
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));
        CloudflareSettings::fake(['api_token' => '', 'proxied' => false]);
    });

    it('stores a token that works and never hands it back', function () {
        fakeCloudflare();

        $response = $this->putJson('/api/app-settings/cloudflare', ['apiToken' => 'new-token', 'proxied' => true])->assertOk();

        $response->assertJsonPath('data.cloudflareConfigured', true)
            ->assertJsonPath('data.cloudflareProxied', true);
        expect($response->getContent())->not->toContain('new-token')
            ->and(app(CloudflareSettings::class)->api_token)->toBe('new-token');

        // Tried with the token being saved, not the one stored.
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer new-token'));
    });

    it('refuses a token Cloudflare refuses, and a first save without one', function () {
        Http::fake([CF.'/*' => Http::response(['success' => false, 'errors' => [['message' => 'Invalid API Token']]], 401)]);

        $this->putJson('/api/app-settings/cloudflare', ['apiToken' => 'bad'])
            ->assertStatus(422)->assertJsonValidationErrors(['apiToken' => 'Invalid API Token']);

        $this->putJson('/api/app-settings/cloudflare', ['proxied' => true])
            ->assertStatus(422)->assertJsonValidationErrors(['apiToken']);

        expect(app(CloudflareSettings::class)->api_token)->toBe('');
    });

    it('repoints every domain that follows the installation when its mode is saved', function () {
        CloudflareSettings::fake(['api_token' => 'kept', 'proxied' => false]);
        Queue::fake();

        $this->putJson('/api/app-settings/cloudflare', ['proxied' => true])->assertOk();

        Queue::assertPushed(SyncCdnDnsJob::class);
    });

    it('flips the mode without being given the token again', function () {
        CloudflareSettings::fake(['api_token' => 'kept', 'proxied' => false]);
        Http::fake();

        $this->putJson('/api/app-settings/cloudflare', ['proxied' => true])->assertOk()
            ->assertJsonPath('data.cloudflareProxied', true);

        expect(app(CloudflareSettings::class)->api_token)->toBe('kept');
        Http::assertNothingSent();
    });

    it('forgets the token on request', function () {
        CloudflareSettings::fake(['api_token' => 'kept', 'proxied' => true]);

        $this->deleteJson('/api/app-settings/cloudflare')->assertOk()
            ->assertJsonPath('data.cloudflareConfigured', false)
            ->assertJsonPath('data.cloudflareProxied', false);

        expect(app(CloudflareSettings::class)->api_token)->toBe('');
    });

    it('lists the zones the stored token sees', function () {
        $this->getJson('/api/app-settings/cloudflare/zones')->assertOk()->assertExactJson(['data' => []]);

        CloudflareSettings::fake(['api_token' => 'kept', 'proxied' => false]);
        fakeCloudflare(zones: [['id' => 'a', 'name' => 'example.com'], ['id' => 'b', 'name' => 'example.org']]);
        $this->getJson('/api/app-settings/cloudflare/zones')->assertOk()
            ->assertExactJson(['data' => ['example.com', 'example.org']]);
    });

    it('says so when the stored token stopped working', function () {
        CloudflareSettings::fake(['api_token' => 'revoked', 'proxied' => false]);
        Http::fake([CF.'/*' => Http::response(['success' => false, 'errors' => [['message' => 'Invalid API Token']]], 401)]);

        $this->getJson('/api/app-settings/cloudflare/zones')->assertStatus(502)
            ->assertJsonPath('message', 'Cloudflare refused the request: Invalid API Token');
    });

    it('is the administrators\' alone', function () {
        Sanctum::actingAs(User::factory()->create(['is_admin' => false]));

        $this->putJson('/api/app-settings/cloudflare', ['apiToken' => 'x'])->assertForbidden();
        $this->deleteJson('/api/app-settings/cloudflare')->assertForbidden();
        $this->getJson('/api/app-settings/cloudflare/zones')->assertForbidden();
    });
});
