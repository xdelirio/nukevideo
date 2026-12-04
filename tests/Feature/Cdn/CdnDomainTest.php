<?php

/**
 * The CDN domains: the panel's endpoints, the certificates the API issues for them with lego, and
 * the files every proxy is handed — the domains it serves, their certificates, its peers.
 */

use App\Jobs\IssueCertificateJob;
use App\Jobs\PushEdgeConfigJob;
use App\Jobs\SyncCdnDnsJob;
use App\Models\CdnDomain;
use App\Models\Node;
use App\Models\User;
use App\Services\CertificateService;
use App\Services\EdgeConfigService;
use App\Services\SSHService;
use App\Settings\AppSettings;
use App\Settings\CloudflareSettings;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeout;
use Symfony\Component\Process\Process as SymfonyProcess;

uses(RefreshDatabase::class);

/** A certificate for `$hostname`, valid from now for `$days`, with its key. */
function selfSigned(string $hostname, int $days = 90): array
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $csr = openssl_csr_new(['commonName' => $hostname], $key);
    $cert = openssl_csr_sign($csr, null, $key, $days, ['digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
    openssl_x509_export($cert, $pem);
    openssl_pkey_export($key, $keyPem);

    return [$pem, $keyPem];
}

/** A domain whose creation asks for nothing: no observer, so no issuance is queued for it. */
function quietDomain(string $hostname): CdnDomain
{
    return CdnDomain::createQuietly(['hostname' => $hostname])->fresh();
}

beforeEach(function () {
    app()->detectEnvironment(fn () => 'production');
    config(['app.url' => 'https://api.example.com']);
    CloudflareSettings::fake(['api_token' => '', 'proxied' => false]);
});

describe('the endpoints', function () {
    beforeEach(function () {
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));
        Queue::fake();
    });

    it('makes the first domain the primary, and another only once it has a certificate', function () {
        $this->postJson('/api/cdn-domains', ['hostname' => 'CDN.Example.com'])
            ->assertCreated()->assertJsonPath('data.isPrimary', true)->assertJsonPath('data.hostname', 'cdn.example.com');
        $second = $this->postJson('/api/cdn-domains', ['hostname' => 'cdn.example.org'])
            ->assertCreated()->assertJsonPath('data.isPrimary', false);

        // Every link would be minted on a name no edge can serve over HTTPS yet.
        $this->patchJson('/api/cdn-domains/'.$second->json('data.id'), ['isPrimary' => true])
            ->assertStatus(422)->assertJsonValidationErrors('isPrimary');

        [$pem, $key] = selfSigned('cdn.example.org');
        CdnDomain::where('hostname', 'cdn.example.org')->first()->forceFill(['certificate' => $pem, 'private_key' => $key])->save();

        $this->patchJson('/api/cdn-domains/'.$second->json('data.id'), ['isPrimary' => true])->assertOk();
        expect(CdnDomain::where('is_primary', true)->pluck('hostname')->all())->toBe(['cdn.example.org']);
    });

    it('hands the primary role to the oldest fallback the edges can serve when the primary goes', function () {
        $primary = CdnDomain::create(['hostname' => 'cdn.example.com', 'is_primary' => true]);
        CdnDomain::create(['hostname' => 'cdn.example.org']);
        [$pem, $key] = selfSigned('cdn.example.net');
        CdnDomain::create(['hostname' => 'cdn.example.net'])->forceFill(['certificate' => $pem, 'private_key' => $key])->saveQuietly();
        CdnDomain::create(['hostname' => 'cdn.example.io']);

        $this->deleteJson("/api/cdn-domains/{$primary->id}")->assertOk();
        expect(CdnDomain::primary()->hostname)->toBe('cdn.example.net');

        // None it could serve: the oldest, rather than no domain to mint with at all.
        $this->deleteJson('/api/cdn-domains/'.CdnDomain::primary()->id)->assertOk();
        expect(CdnDomain::primary()->hostname)->toBe('cdn.example.org');
    });

    it('changes nothing when it refuses a promotion', function () {
        CdnDomain::create(['hostname' => 'cdn.example.com', 'is_primary' => true]);
        $second = CdnDomain::create(['hostname' => 'cdn.example.org']);

        $this->patchJson("/api/cdn-domains/{$second->id}", ['isPrimary' => true, 'cloudflareProxied' => true])
            ->assertStatus(422)->assertJsonValidationErrors('isPrimary');

        expect($second->fresh()->cloudflare_proxied)->toBeNull();
    });

    it('accepts nothing but a DNS name, once', function (string $hostname) {
        CdnDomain::create(['hostname' => 'cdn.example.com']);

        $this->postJson('/api/cdn-domains', ['hostname' => $hostname])->assertStatus(422)->assertJsonValidationErrors('hostname');
    })->with([
        'a single label' => ['localhost'],
        'a path' => ['cdn.example.com/x'],
        'nginx syntax' => ['cdn.example.com; include /etc/passwd'],
        'a wildcard' => ['*.example.com'],
        'an address' => ['203.0.113.10'],
        'taken' => ['cdn.example.com'],
    ]);

    it('lists what the domains resolve to, for DNS kept by hand', function () {
        Node::create(['name' => 'edge', 'ip_address' => '203.0.113.10', 'type' => 'proxy', 'is_active' => true, 'last_healthy_at' => now()]);
        // Created but never deployed: nothing listens there yet.
        Node::create(['name' => 'new', 'ip_address' => '203.0.113.11', 'type' => 'proxy', 'is_active' => true]);
        // On the LAN: the sync never publishes it, so neither is it listed.
        Node::create(['name' => 'lan', 'ip_address' => '10.0.0.12', 'type' => 'proxy', 'is_active' => true, 'last_healthy_at' => now()]);
        CdnDomain::create(['hostname' => 'cdn.example.com', 'is_primary' => true]);

        $this->getJson('/api/cdn-domains')->assertOk()
            ->assertJsonPath('data.0.hostname', 'cdn.example.com')
            ->assertJsonPath('meta.addresses', ['203.0.113.10'])
            ->assertJsonPath('meta.cloudflareConfigured', false)
            ->assertJsonPath('meta.tls', true)
            ->assertJsonMissingPath('data.0.privateKey');
    });

    it('queues an issuance on request', function () {
        $domain = quietDomain('cdn.example.com');
        CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => false]);

        $this->postJson("/api/cdn-domains/{$domain->id}/certificate")->assertStatus(202);

        // Asked for now, whether or not it is due: a renewal the operator wants.
        Queue::assertPushed(IssueCertificateJob::class, fn ($job) => $job->domainId === $domain->id && $job->force);
    });

    it('is the administrators\' alone', function () {
        Sanctum::actingAs(User::factory()->create(['is_admin' => false]));

        $this->getJson('/api/cdn-domains')->assertForbidden();
        $this->postJson('/api/cdn-domains', ['hostname' => 'cdn.example.com'])->assertForbidden();
    });
});

describe('the certificates', function () {
    it('asks for one as soon as a domain is created, and says on it why none came without a token', function () {
        Queue::fake();
        $domain = CdnDomain::create(['hostname' => 'cdn.example.org']);
        Queue::assertPushed(IssueCertificateJob::class, fn ($job) => $job->domainId === $domain->id);

        (new IssueCertificateJob($domain->id))->handle(app(CertificateService::class));
        expect($domain->fresh()->certificate_error)->toContain('Cloudflare API token');
    });

    it('issues with lego over the Cloudflare DNS challenge and stores what it got', function () {
        CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => false]);
        $domain = quietDomain('cdn.example.com');
        [$pem, $key] = selfSigned('cdn.example.com');

        Process::fake(function (PendingProcess $process) use ($pem, $key) {
            @mkdir(CertificateService::legoPath().'/certificates', 0777, true);
            file_put_contents(CertificateService::legoPath().'/certificates/cdn.example.com.crt', $pem);
            file_put_contents(CertificateService::legoPath().'/certificates/cdn.example.com.key', $key);

            return Process::result();
        });

        app(CertificateService::class)->issue($domain);

        Process::assertRan(fn (PendingProcess $process) => $process->command[0] === 'lego'
            && in_array('--dns', $process->command, true) && in_array('cloudflare', $process->command, true)
            && in_array('cdn.example.com', $process->command, true)
            // A fixed wait, not lego's propagation checks: those need DNS straight to
            // Cloudflare's nameservers, which a firewalled host does not get back.
            && str_contains(implode(' ', $process->command), '--dns.propagation.wait 60s')
            && $process->environment['CF_DNS_API_TOKEN'] === 'cf-token');

        $domain->refresh();
        expect($domain->hasCertificate())->toBeTrue()
            ->and($domain->certificate_error)->toBeNull()
            ->and($domain->certificate_expires_at->diffInDays(now(), true))->toBeGreaterThan(88)
            ->and(app(CertificateService::class)->due($domain))->toBeFalse();

        array_map('unlink', glob(CertificateService::legoPath().'/certificates/cdn.example.com.*'));
    });

    it('records lego\'s own words when it fails', function () {
        CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => false]);
        $domain = quietDomain('cdn.example.com');
        Process::fake(fn () => Process::result(errorOutput: 'level=ERROR msg=Error error="cloudflare: failed to find zone example.com"', exitCode: 1));

        expect(fn () => app(CertificateService::class)->issue($domain))->toThrow(RuntimeException::class, 'failed to find zone');
        expect($domain->fresh()->certificate_error)->toContain('failed to find zone');
    });

    it('is due with a third of its lifetime left, or with none at all', function () {
        $domain = quietDomain('cdn.example.com');
        expect(app(CertificateService::class)->due($domain))->toBeTrue();

        [$pem, $key] = selfSigned('cdn.example.com', 90);
        $domain->forceFill(['certificate' => $pem, 'private_key' => $key, 'certificate_expires_at' => now()->addDays(90)])->save();
        expect(app(CertificateService::class)->due($domain))->toBeFalse();

        $this->travel(61)->days();
        expect(app(CertificateService::class)->due($domain->fresh()))->toBeTrue();
    });

    it('says on the domain why a renewal without a token to answer the challenge with issued nothing', function () {
        $domain = quietDomain('cdn.example.com');
        $domain->forceFill(['certificate_error' => null])->saveQuietly();
        Queue::fake();

        expect(app(CertificateService::class)->renewDue())->toBe(1);
        Queue::assertPushed(IssueCertificateJob::class, fn ($job) => $job->domainId === null);

        (new IssueCertificateJob)->handle(app(CertificateService::class));
        expect($domain->fresh()->certificate_error)->toContain('Cloudflare API token');
        Queue::assertNotPushed(PushEdgeConfigJob::class);
    });

    it('renews the due domains in one job, one after the other', function () {
        // lego runs one at a time; side by side, the later jobs would only wait until they gave up.
        CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => false]);
        quietDomain('a.example.com');
        quietDomain('b.example.com');
        Queue::fake();

        expect(app(CertificateService::class)->renewDue())->toBe(2);

        Queue::assertPushed(IssueCertificateJob::class, 1);
        Queue::assertPushed(IssueCertificateJob::class, fn ($job) => $job->domainId === null && ! $job->force && $job->connection === IssueCertificateJob::CONNECTION);
    });

    it('issues every due domain past one that was refused, and skips the ones not due', function () {
        CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => false]);
        $refused = quietDomain('a.example.com');
        $valid = quietDomain('b.example.com');
        $due = quietDomain('c.example.com');
        [$pem, $key] = selfSigned('b.example.com');
        $valid->forceFill(['certificate' => $pem, 'private_key' => $key, 'certificate_expires_at' => now()->addDays(90)])->saveQuietly();

        $issued = [];
        $real = app(CertificateService::class);
        $this->mock(CertificateService::class, function ($mock) use ($real, $refused, &$issued) {
            $mock->shouldReceive('due')->andReturnUsing(fn (CdnDomain $d) => $real->due($d));
            $mock->shouldReceive('issue')->andReturnUsing(function (CdnDomain $d, bool $force) use ($refused, &$issued) {
                $issued[] = [$d->hostname, $force];
                if ($d->is($refused)) {
                    throw new RuntimeException('lego failed');
                }

                return true;
            });
        });
        Queue::fake();

        (new IssueCertificateJob)->handle(app(CertificateService::class));

        expect($issued)->toBe([['a.example.com', false], ['c.example.com', false]]);
        Queue::assertPushed(PushEdgeConfigJob::class, 1);
    });

    it('does not order a certificate again once another request for the name got it', function () {
        // A domain just added, and the hourly run finding it still without one: the second asks
        // once lego is free, and by then it is not due.
        CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => false]);
        $domain = quietDomain('cdn.example.com');
        [$pem, $key] = selfSigned('cdn.example.com');
        CdnDomain::whereKey($domain->id)->first()->forceFill(['certificate' => $pem, 'private_key' => $key, 'certificate_expires_at' => now()->addDays(90)])->saveQuietly();
        Process::fake();

        expect(app(CertificateService::class)->issue($domain, force: false))->toBeFalse();
        Process::assertNothingRan();
    });

    it('records why when lego waits too long for another issuance', function () {
        CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => false]);
        $domain = quietDomain('cdn.example.com');

        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('block')->once()->andThrow(new LockTimeoutException);
        Cache::shouldReceive('lock')->with('cdn:lego', Mockery::any())->andReturn($lock);
        expect(fn () => app(CertificateService::class)->issue($domain))->toThrow(RuntimeException::class);
        expect($domain->fresh()->certificate_error)->toContain('Other certificates were being issued');
    });

    it('records why when lego runs too long', function () {
        CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => false]);
        $domain = quietDomain('cdn.example.com');

        Process::fake(fn () => throw new ProcessTimedOutException(new SymfonyTimeout(new SymfonyProcess(['lego']), SymfonyTimeout::TYPE_GENERAL), Process::result()));
        expect(fn () => app(CertificateService::class)->issue($domain))->toThrow(RuntimeException::class);
        expect($domain->fresh()->certificate_error)->toContain('lego did not finish');
    });

    it('records on the domain an issuance killed on its way', function () {
        $domain = quietDomain('cdn.example.com');
        $domain->forceFill(['certificate_error' => null])->saveQuietly();

        (new IssueCertificateJob($domain->id))->failed(new RuntimeException('has timed out'));

        expect($domain->fresh()->certificate_error)->toBe('The issuance did not finish: has timed out');
    });

    it('is due at a third of a short certificate\'s lifetime, not at 30 days', function () {
        $domain = quietDomain('cdn.example.com');
        [$pem, $key] = selfSigned('cdn.example.com', 6);
        $domain->forceFill(['certificate' => $pem, 'private_key' => $key, 'certificate_expires_at' => now()->addDays(6)])->save();

        expect(app(CertificateService::class)->due($domain))->toBeFalse();
        $this->travel(3)->days();
        expect(app(CertificateService::class)->due($domain->fresh()))->toBeFalse();
        $this->travel(2)->days();
        expect(app(CertificateService::class)->due($domain->fresh()))->toBeTrue();
    });

    it('has a new certificate pushed to the proxies', function () {
        $domain = quietDomain('cdn.example.com');
        $this->mock(CertificateService::class)->shouldReceive('issue')->once()->andReturn(true);
        Queue::fake();

        (new IssueCertificateJob($domain->id, force: true))->handle(app(CertificateService::class));

        Queue::assertPushed(PushEdgeConfigJob::class, 1);
    });

    it('points the DNS once the edges have the files, and tries a proxy that missed them again in a few minutes', function () {
        $order = [];
        $this->mock(EdgeConfigService::class)->shouldReceive('pushAll')->twice()->andReturnUsing(function () use (&$order) {
            // The DNS waits for the files: pointed at the fleet first, a new name would reach
            // edges that cannot serve it yet.
            $order[] = Queue::pushed(SyncCdnDnsJob::class)->isEmpty() ? 'push' : 'push after the DNS';

            return count($order) > 1;
        });
        CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => false]);
        Queue::fake([SyncCdnDnsJob::class]);

        $job = (new PushEdgeConfigJob)->withFakeQueueInteractions();
        $job->handle(app(EdgeConfigService::class));
        $job->assertReleased(delay: 300);

        expect($order)->toBe(['push']);
        Queue::assertPushed(SyncCdnDnsJob::class);

        // The second attempt is the last: a node down for good is a warning, not a failed job.
        $retry = (new PushEdgeConfigJob)->withFakeQueueInteractions();
        $retry->job->attempts = 2;
        $retry->handle(app(EdgeConfigService::class));
        $retry->assertNotReleased();
    });

    it('says so on the console when there is no token to renew with', function () {
        quietDomain('cdn.example.com');

        $this->artisan('cdn:certificates')->expectsOutputToContain('No Cloudflare API token')->assertFailed();

        CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => false]);
        Queue::fake();
        $this->artisan('cdn:certificates')->expectsOutputToContain('Queued 1 certificate(s).')->assertSuccessful();
    });

    it('refuses to queue a certificate there is no token to issue with', function () {
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));
        $domain = quietDomain('cdn.example.com');
        Queue::fake();

        $this->postJson("/api/cdn-domains/{$domain->id}/certificate")->assertStatus(422)->assertJsonValidationErrors('certificate');
        Queue::assertNotPushed(IssueCertificateJob::class);
    });

    it('refuses to queue a certificate a plain-HTTP installation would never use', function () {
        app()->detectEnvironment(fn () => 'local');
        config(['app.url' => 'http://api.nukevideo.localhost']);
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));
        $domain = quietDomain('cdn.example.com');
        // A token stored: only the plain-HTTP rule can be what refuses.
        CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => false]);
        Queue::fake();

        $this->postJson("/api/cdn-domains/{$domain->id}/certificate")->assertStatus(422)->assertJsonValidationErrors('certificate');
        Queue::assertNotPushed(IssueCertificateJob::class);
    });
});

describe('what the edges are handed', function () {
    function meshNode(array $attributes = []): Node
    {
        static $n = 0;
        $n++;

        return Node::create([
            'name' => "edge-{$n}", 'user' => 'deploy', 'ip_address' => "203.0.113.{$n}", 'type' => 'proxy',
            'is_active' => true, 'last_healthy_at' => now(), ...$attributes,
        ]);
    }

    it('lists the same peers, in the same order, on every proxy — a drained one asking them too', function () {
        $a = meshNode(['private_address' => '10.1.0.2']);
        $b = meshNode(['private_address' => '10.1.0.3']);
        $drained = meshNode(['private_address' => '10.1.0.4', 'is_draining' => true]);

        $peers = "server 10.1.0.2:8090 max_fails=1 fail_timeout=10s;\nserver 10.1.0.3:8090 max_fails=1 fail_timeout=10s;\n";

        expect(app(EdgeConfigService::class)->peers($a))->toBe($peers)
            ->and(app(EdgeConfigService::class)->peers($b))->toBe($peers)
            ->and(app(EdgeConfigService::class)->peers($drained))->toBe($peers);
    });

    it('lists itself while it is deployed, and is on nobody else\'s ring until it has been', function () {
        $peer = meshNode(['private_address' => '10.1.0.2']);
        $joining = meshNode(['private_address' => '10.1.0.5', 'last_healthy_at' => null]);

        $edges = app(EdgeConfigService::class);
        // Alone on its ring: its own port on loopback, rather than out through Docker's relay.
        expect($edges->peers($peer))->toBe("server 127.0.0.1:8090;\n")
            ->and($edges->peers($joining))->toBe("server 10.1.0.2:8090 max_fails=1 fail_timeout=10s;\nserver 10.1.0.5:8090 max_fails=1 fail_timeout=10s;\n");
    });

    it('accepts an IPv4 private address only', function () {
        // The edges reach each other from inside docker's network, which has no IPv6.
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));
        $node = meshNode();

        $this->patchJson("/api/nodes/{$node->id}", ['privateAddress' => 'fd00::3'])->assertStatus(422)->assertJsonValidationErrors('privateAddress');
        $this->patchJson("/api/nodes/{$node->id}", ['privateAddress' => '10.1.0.3'])->assertOk();
    });

    it('keeps the cache of a proxy off the private network to itself', function () {
        meshNode(['private_address' => '10.1.0.2']);
        $alone = meshNode();

        expect(app(EdgeConfigService::class)->peers($alone))->toBe("server 127.0.0.1:8090;\n");
    });

    it('serves every domain that has a certificate, each with its own', function () {
        $node = meshNode();
        [$pem, $key] = selfSigned('cdn.example.com');
        quietDomain('cdn.example.com')->forceFill(['certificate' => $pem, 'private_key' => $key])->save();
        quietDomain('pending.example.org');

        $files = app(EdgeConfigService::class)->files($node);

        expect(array_keys($files))->toBe(['peers.conf', 'servers.conf', 'certs/cdn.example.com.crt', 'certs/cdn.example.com.key'])
            ->and($files['certs/cdn.example.com.key'])->toBe($key)
            ->and($files['servers.conf'])->toContain('server_name cdn.example.com;')
            ->and($files['servers.conf'])->toContain('ssl_certificate /etc/nukevideo/edge/certs/cdn.example.com.crt;')
            ->and($files['servers.conf'])->toContain('include /usr/local/nginx/conf/edge-server.conf;')
            ->and($files['servers.conf'])->not->toContain('pending.example.org');
    });

    it('pushes to every deployed proxy and reloads it, skipping the ones never deployed', function () {
        AppSettings::fake(['ssh_private_key' => 'PRIVATE', 'ssh_public_key' => 'ssh-ed25519 AAAA nukevideo', 'ssh_fingerprint' => 'ff']);
        $deployed = meshNode();
        // Still finishing its sessions: a renewed certificate must reach it too.
        $draining = meshNode(['is_draining' => true]);
        meshNode(['last_healthy_at' => null]);
        meshNode(['is_active' => false]);
        meshNode(['type' => 'worker']);

        $scripts = [];
        $this->mock(SSHService::class)->shouldReceive('run')->andReturnUsing(function (...$args) use (&$scripts) {
            $scripts[$args[0]] = $args[5];   // ip, input

            return '';
        });

        expect(app(EdgeConfigService::class)->pushAll())->toBeTrue()
            ->and(array_keys($scripts))->toBe([$deployed->ip_address, $draining->ip_address])
            ->and($scripts[$deployed->ip_address])->toContain('write_edge_config()')
            ->and($scripts[$deployed->ip_address])->toContain("\nwrite_edge_config\nreload_edge\n")
            ->and($scripts[$deployed->ip_address])->toContain('EDGE_FILES=');
    });

    it('tells the edges when a proxy leaves the ring, and leaves a new private address to its deploy', function () {
        Queue::fake();
        $node = Node::create(['name' => 'edge', 'ip_address' => '203.0.113.9', 'type' => 'proxy', 'is_active' => true]);
        $worker = Node::create(['name' => 'w', 'ip_address' => '10.0.0.9', 'type' => 'worker', 'is_active' => true]);
        $release = fn () => (new UniqueLock(app(CacheRepository::class)))->release(new PushEdgeConfigJob);

        $node->update(['name' => 'renamed']);
        // Its edge listens there only from its next deploy, which tells the others.
        $node->update(['private_address' => '10.1.0.9']);
        $worker->update(['is_active' => false]);
        Queue::assertNotPushed(PushEdgeConfigJob::class);

        $node->update(['is_draining' => true]);
        Queue::assertPushed(PushEdgeConfigJob::class, 1);
        $release();
        $node->update(['is_active' => false]);
        Queue::assertPushed(PushEdgeConfigJob::class, 2);
        $release();
        $node->delete();
        Queue::assertPushed(PushEdgeConfigJob::class, 3);
    });
});

/**
 * What the node does with the files: run here under bash, the way it runs over SSH, with docker
 * stubbed. The rules that matter are the ones a PHP test cannot see — the keys of removed domains
 * removed, and files nginx refuses never left on disk for the next start of the edge.
 */
describe('the edge config on the node', function () {
    function runEdgeConfig(string $workdir, array $files, bool $nginxAccepts = true): ProcessResult
    {
        $variable = collect($files)->map(fn (string $contents, string $path) => $path.' '.base64_encode($contents))->implode("\n");
        $script = 'set -e; SUDO=""; . "$SCRIPT";'
            .' docker() { case "$1" in info) return 0;; inspect) echo true;; exec) [ "$4" != "-t" ] || [ "$NGINX_OK" = 1 ];; esac; };'
            .' write_edge_config; reload_edge';

        return Process::env([
            'SCRIPT' => resource_path('deploy/edge-config.sh'), 'WORKDIR' => $workdir,
            'SERVICE_CONTAINER' => 'edge', 'EDGE_FILES' => $variable, 'NGINX_OK' => $nginxAccepts ? '1' : '0',
        ])->run(['bash', '-c', $script]);
    }

    beforeEach(function () {
        $this->workdir = sys_get_temp_dir().'/edge-config-'.uniqid();
        mkdir($this->workdir);
    });

    afterEach(function () {
        Process::run(['rm', '-rf', $this->workdir]);
    });

    it('writes the files, and removes the keys of a domain that went', function () {
        expect(runEdgeConfig($this->workdir, ['peers.conf' => 'a', 'servers.conf' => 'b', 'certs/x.com.crt' => 'C', 'certs/x.com.key' => 'K'])->successful())->toBeTrue();
        expect(runEdgeConfig($this->workdir, ['peers.conf' => 'a2', 'servers.conf' => ''])->successful())->toBeTrue();

        expect(file_get_contents("{$this->workdir}/edge/peers.conf"))->toBe('a2')
            ->and(glob("{$this->workdir}/edge/certs/*"))->toBe([])
            // Nor in the copy kept for going back, once the new files are in use.
            ->and(file_exists("{$this->workdir}/edge/.previous"))->toBeFalse()
            ->and(substr(sprintf('%o', fileperms("{$this->workdir}/edge/peers.conf")), -3))->toBe('600');
    });

    it('puts the previous files back when one of the new ones cannot be written', function () {
        runEdgeConfig($this->workdir, ['peers.conf' => 'old', 'servers.conf' => 'old', 'certs/x.com.crt' => 'C', 'certs/x.com.key' => 'K']);

        // servers.conf is written, then the certificate fails (as on a full disk): left like
        // that, the edge would name a certificate that is not there at its next start.
        $variable = 'servers.conf '.base64_encode('new')."\ncerts/y.com.crt !!not-base64!!";
        $result = Process::env(['SCRIPT' => resource_path('deploy/edge-config.sh'), 'WORKDIR' => $this->workdir, 'EDGE_FILES' => $variable])
            ->run(['bash', '-c', 'set -e; SUDO=""; . "$SCRIPT"; write_edge_config']);

        expect($result->successful())->toBeFalse()
            ->and($result->output())->toContain('the previous edge config is back in place')
            ->and(file_get_contents("{$this->workdir}/edge/servers.conf"))->toBe('old')
            ->and(file_get_contents("{$this->workdir}/edge/certs/x.com.crt"))->toBe('C')
            ->and(glob("{$this->workdir}/edge/certs/y.com.*"))->toBe([]);
    });

    it('puts the previous files back when nginx refuses the new ones', function () {
        runEdgeConfig($this->workdir, ['peers.conf' => 'old', 'servers.conf' => 'old', 'certs/x.com.crt' => 'C', 'certs/x.com.key' => 'K']);

        $result = runEdgeConfig($this->workdir, ['peers.conf' => 'new', 'servers.conf' => 'new', 'certs/y.com.crt' => 'C2', 'certs/y.com.key' => 'K2'], nginxAccepts: false);

        expect($result->successful())->toBeFalse()
            ->and(substr(sprintf('%o', fileperms("{$this->workdir}/edge")), -3))->toBe('700')
            ->and(file_get_contents("{$this->workdir}/edge/servers.conf"))->toBe('old')
            ->and(file_get_contents("{$this->workdir}/edge/certs/x.com.crt"))->toBe('C')
            ->and(file_exists("{$this->workdir}/edge/certs/y.com.crt"))->toBeFalse();
    });
});
