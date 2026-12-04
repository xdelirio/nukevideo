<?php

/**
 * Where viewers are sent now that a domain names the whole fleet: which hostnames a link is minted
 * with ({@see CdnHosts}), which proxies a domain resolves to ({@see Node::servingSet()}), which
 * proxies share their caches ({@see Node::meshPeers()}), and the probe that moves a silent node out
 * of the DNS.
 */

use App\Console\Commands\ProbeProxyNodes;
use App\Jobs\IssueCertificateJob;
use App\Jobs\SyncCdnDnsJob;
use App\Models\CdnDomain;
use App\Models\Node;
use App\Services\Cdn\CdnHosts;
use App\Settings\CdnSettings;
use App\Settings\CloudflareSettings;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function fleetProxy(array $attributes = []): Node
{
    static $n = 0;
    $n++;

    return Node::create([
        'ip_address' => "203.0.113.{$n}",
        'user' => 'deploy',
        'name' => "edge-{$n}",
        'type' => 'proxy',
        'is_active' => true,
        'last_healthy_at' => now(),
        ...$attributes,
    ]);
}

/** Hosts with nothing memoized yet — what a fresh request or job is handed. */
function hosts(): CdnHosts
{
    // Scoped: forgetting the scope is the request boundary Octane and Horizon draw.
    app()->forgetScopedInstances();

    return app(CdnHosts::class);
}

beforeEach(function () {
    app()->detectEnvironment(fn () => 'production');
    config(['app.url' => 'https://api.example.com']);
    CdnSettings::fake(['token_secret' => 'secret']);
    CloudflareSettings::fake(['api_token' => '', 'proxied' => false]);
});

describe('the hostnames links are minted with', function () {
    it('mints with the primary, whatever the order the domains were added in', function () {
        fleetProxy();
        CdnDomain::create(['hostname' => 'b.example.net']);
        CdnDomain::create(['hostname' => 'cdn.example.com', 'is_primary' => true]);
        CdnDomain::create(['hostname' => 'a.example.org']);

        expect(hosts()->primary())->toBe('cdn.example.com');
    });

    it('resolves them once however many links one request mints', function () {
        fleetProxy();
        CdnDomain::create(['hostname' => 'cdn.example.com', 'is_primary' => true]);

        $hosts = hosts();
        $hosts->primary();

        DB::enableQueryLog();
        foreach (range(1, 25) as $i) {
            $hosts->primary();
        }

        // A listing resolves a thumbnail AND a storyboard URL per row.
        expect(DB::getQueryLog())->toBeEmpty();
    });

    it('holds its answer for its own lifetime and no longer', function () {
        CdnDomain::create(['hostname' => 'cdn.example.com', 'is_primary' => true]);
        $hosts = hosts();
        expect($hosts->primary())->toBeNull();

        fleetProxy();

        expect($hosts->primary())->toBeNull()
            ->and(hosts()->primary())->toBe('cdn.example.com');
    });

    it('has nothing to offer without a proxy to reach, draining ones included', function () {
        CdnDomain::create(['hostname' => 'cdn.example.com', 'is_primary' => true]);
        fleetProxy(['is_draining' => true]);
        fleetProxy(['is_active' => false]);

        expect(hosts()->primary())->toBeNull();
    });

    it('still mints for a fleet the probe has condemned', function () {
        // The DNS keeps such a fleet too ({@see Node::servingSet}): the probe is likelier wrong
        // than every node dead, and a link that may fail beats a 503 that surely does.
        CdnDomain::create(['hostname' => 'cdn.example.com', 'is_primary' => true]);
        fleetProxy(['health_failures' => 10]);

        expect(hosts()->primary())->toBe('cdn.example.com');
    });
});

describe('the proxies a domain resolves to', function () {
    it('leaves out draining nodes and nodes the probe has given up on', function () {
        $kept = fleetProxy();
        fleetProxy(['is_draining' => true]);
        fleetProxy(['health_failures' => Node::HEALTH_FAILURE_THRESHOLD]);
        fleetProxy(['is_active' => false]);
        fleetProxy(['type' => 'worker']);

        expect(Node::servingSet()->pluck('id')->all())->toBe([$kept->id]);
    });

    it('tolerates failures below the threshold', function () {
        // One slow answer must not take a node out of every domain.
        $flaky = fleetProxy(['health_failures' => Node::HEALTH_FAILURE_THRESHOLD - 1]);

        expect(Node::servingSet()->pluck('id')->all())->toBe([$flaky->id]);
    });

    it('keeps every node when the probe has condemned them all, but never a draining one', function () {
        $a = fleetProxy(['health_failures' => 10]);
        $b = fleetProxy(['health_failures' => 10]);
        fleetProxy(['health_failures' => 10, 'is_draining' => true]);

        expect(Node::servingSet()->pluck('id')->all())->toBe([$a->id, $b->id]);
    });
});

describe('the proxies that share their caches', function () {
    it('are the routable deployed ones on the private network', function () {
        $peer = fleetProxy(['private_address' => '10.1.0.1']);
        // Down by the probe, still a peer: the other edges skip it on their own, and moving its
        // whole share of the catalogue for three missed probes would be a cold cache.
        $silent = fleetProxy(['private_address' => '10.1.0.2', 'health_failures' => 10]);
        // Never deployed: nothing listens on its address yet.
        fleetProxy(['private_address' => '10.1.0.3', 'last_healthy_at' => null]);
        fleetProxy();
        fleetProxy(['private_address' => '10.1.0.5', 'is_draining' => true]);

        expect(Node::meshPeers()->pluck('id')->all())->toBe([$peer->id, $silent->id]);
    });
});

describe('nodes:probe', function () {
    beforeEach(function () {
        CdnDomain::create(['hostname' => 'cdn.example.com', 'is_primary' => true])
            ->forceFill(['certificate' => 'PEM', 'private_key' => 'KEY'])->saveQuietly();
    });

    it('asks each node for the primary domain, at its own address', function () {
        // The name resolves to every proxy: without pinning the address, every probe would ask
        // whichever one a resolver picked, and a dead node could pass on a neighbour's answer.
        $nodes = collect([fleetProxy(), fleetProxy()])->keyBy('ip_address');
        $resolved = [];
        Http::fake(function (Request $request, array $options) use ($nodes, &$resolved) {
            $pin = $options['curl'][CURLOPT_RESOLVE][0];
            $resolved[] = $pin;

            return Http::response('', 204, [ProbeProxyNodes::HEADER => (string) $nodes[explode(':', $pin, 3)[2]]->id]);
        });

        $this->artisan('nodes:probe')->assertSuccessful();

        expect($resolved)->toEqualCanonicalizing($nodes->keys()->map(fn ($ip) => "cdn.example.com:443:{$ip}")->all())
            ->and($nodes->every(fn (Node $node) => $node->fresh()->last_healthy_at !== null))->toBeTrue();
        Http::assertSent(fn (Request $r) => $r->url() === 'https://cdn.example.com/healthz');
    });

    it('puts back in the DNS a node found answering at an address it was just given', function () {
        CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => false]);
        Queue::fake();
        // An address corrected for the same machine: out of the DNS until something answers there.
        $node = fleetProxy(['last_healthy_at' => null]);
        Http::fake(['https://cdn.example.com/healthz' => Http::response('', 204, [ProbeProxyNodes::HEADER => (string) $node->id])]);

        $this->artisan('nodes:probe')->assertSuccessful();

        expect($node->fresh()->last_healthy_at)->not->toBeNull();
        Queue::assertPushed(SyncCdnDnsJob::class, 1);
    });

    it('asks a node by its address while no domain can be served', function (bool $uncertified) {
        $uncertified
            ? CdnDomain::query()->update(['certificate' => null])
            : CdnDomain::query()->delete();
        $node = fleetProxy();
        Http::fake(['http://203.0.113.*/healthz' => Http::response('', 204, [ProbeProxyNodes::HEADER => (string) $node->id])]);

        $this->artisan('nodes:probe')->assertSuccessful();

        // Every edge refuses a name it has no certificate for: asking through it would condemn
        // the whole fleet.
        Http::assertSent(fn (Request $r) => $r->url() === "http://{$node->ip_address}/healthz");
    })->with(['no domain' => [false], 'a primary without its certificate' => [true]]);

    it('counts silence, clears it on the first good answer, and moves the DNS only when what it points at changes', function () {
        CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => false]);
        Queue::fake();
        $node = fleetProxy();
        // Answering throughout. Without it the one node leaving would change nothing — a fleet
        // with none healthy is pointed at all.
        $other = fleetProxy();

        $status = 500;
        Http::fake(function (Request $request, array $options) use (&$status, $node, $other) {
            return str_ends_with($options['curl'][CURLOPT_RESOLVE][0], $other->ip_address)
                ? Http::response('', 204, [ProbeProxyNodes::HEADER => (string) $other->id])
                : Http::response('', $status, [ProbeProxyNodes::HEADER => (string) $node->id]);
        });

        foreach (range(1, Node::HEALTH_FAILURE_THRESHOLD - 1) as $i) {
            $this->artisan('nodes:probe')->assertSuccessful();
        }
        Queue::assertNotPushed(SyncCdnDnsJob::class);

        // The fake queue never runs a job, so its unique lock is released by hand before each
        // probe: otherwise a second trigger would be swallowed and "changes nothing" would pass
        // whatever the probe did.
        $release = fn () => (new UniqueLock(app(CacheRepository::class)))->release(new SyncCdnDnsJob);

        // The failure that crosses the threshold takes it out of the DNS; one more changes nothing.
        $this->artisan('nodes:probe')->assertSuccessful();
        expect($node->fresh()->isHealthy())->toBeFalse();
        Queue::assertPushed(SyncCdnDnsJob::class, 1);
        $release();
        $this->artisan('nodes:probe')->assertSuccessful();
        Queue::assertPushed(SyncCdnDnsJob::class, 1);

        // Back, and back in the DNS; staying up changes nothing.
        $status = 204;
        $release();
        $this->artisan('nodes:probe')->assertSuccessful();
        expect($node->fresh()->isHealthy())->toBeTrue();
        Queue::assertPushed(SyncCdnDnsJob::class, 2);
        $release();
        $this->artisan('nodes:probe')->assertSuccessful();
        Queue::assertPushed(SyncCdnDnsJob::class, 2);
    });

    it('does not take a 200 from something that is not the edge as the edge being up', function () {
        // A reverse proxy with no route answers 404, Cloudflare 403 or a challenge page, an address
        // that moved somebody else's site. The header is the only thing that proves nginx answered.
        $node = fleetProxy();
        Http::fake(['https://cdn.example.com/healthz' => Http::response('<html>welcome</html>', 200)]);

        $this->artisan('nodes:probe')->assertSuccessful();

        expect($node->fresh()->health_failures)->toBe(1);
    });

    it('does not mistake one edge for another', function () {
        $node = fleetProxy();
        Http::fake(['https://cdn.example.com/healthz' => Http::response('', 204, [ProbeProxyNodes::HEADER => '999'])]);

        $this->artisan('nodes:probe')->assertSuccessful();

        expect($node->fresh()->health_failures)->toBe(1);
    });

    it('leaves inactive nodes alone', function () {
        $inactive = fleetProxy(['is_active' => false, 'health_failures' => 2]);
        Http::fake();

        $this->artisan('nodes:probe')->assertSuccessful();

        Http::assertNothingSent();
        expect($inactive->fresh()->health_failures)->toBe(2);
    });
});

/**
 * A development stack served over plain HTTP: the edges terminate no TLS, so a domain needs no
 * certificate to be pointed at the fleet, probed through, or minted on.
 */
describe('a plain-HTTP installation', function () {
    beforeEach(function () {
        app()->detectEnvironment(fn () => 'local');
        config(['app.url' => 'http://api.nukevideo.localhost']);
        CloudflareSettings::fake(['api_token' => 'cf-token', 'proxied' => false]);
    });

    it('points a new domain at the fleet at once, and asks for no certificate', function () {
        Queue::fake();

        CdnDomain::create(['hostname' => 'cdn.example.com']);

        Queue::assertPushed(SyncCdnDnsJob::class);
        Queue::assertNotPushed(IssueCertificateJob::class);
    });

    it('probes each node through the primary on port 80', function () {
        CdnDomain::create(['hostname' => 'cdn.example.com', 'is_primary' => true]);
        $node = fleetProxy();
        $resolved = [];
        Http::fake(function (Request $request, array $options) use ($node, &$resolved) {
            $resolved[] = [$request->url(), $options['curl'][CURLOPT_RESOLVE][0] ?? null];

            return Http::response('', 204, [ProbeProxyNodes::HEADER => (string) $node->id]);
        });

        $this->artisan('nodes:probe')->assertSuccessful();

        expect($resolved)->toBe([['http://cdn.example.com/healthz', "cdn.example.com:80:{$node->ip_address}"]]);
    });
});
