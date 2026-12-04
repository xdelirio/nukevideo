<?php

/**
 * One scheme for everything that reaches a proxy node: the links the API mints, the health probe,
 * and whether the edge terminates TLS itself. It comes from APP_URL, so a development stack served
 * over HTTPS works the same as production, and one served over plain HTTP keeps working too.
 */

use App\Models\CdnDomain;
use App\Models\Node;
use App\Services\NodeService;
use App\Settings\AppSettings;
use App\Settings\CdnSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    app()->detectEnvironment(fn () => 'local');
    config(['nuke.registry' => '10.0.0.240:5000']);
    AppSettings::fake(['ssh_private_key' => 'PRIVATE', 'ssh_public_key' => 'ssh-ed25519 AAAA nukevideo', 'ssh_fingerprint' => 'ff']);
    CdnSettings::fake(['token_secret' => 'secret']);

    $this->node = Node::create([
        'ip_address' => '10.0.0.240', 'user' => 'deploy', 'name' => 'edge', 'type' => 'proxy', 'is_active' => true,
    ]);
    CdnDomain::create(['hostname' => 'nv-cdn.delirio.org', 'is_primary' => true]);
    // Read per test: the container prefix follows the environment, which a test may switch.
    $this->router = fn () => Node::containerPrefix()."-proxy-{$this->node->id}";
});

it('serves the edge over TLS when APP_URL is https, even in development', function () {
    config(['app.url' => 'https://nv-api.delirio.org']);

    $script = app(NodeService::class)->buildDeployScript($this->node, []);
    $router = ($this->router)();

    expect(Node::proxyScheme())->toBe('https://')
        ->and($script)->toContain("LINKS_TLS=1\n")
        // What a host's own reverse proxy routes by, when one sits in front: every domain.
        ->and($script)->toContain("traefik.http.routers.{$router}.rule=Host(`nv-cdn.delirio.org`)")
        ->and($script)->toContain("traefik.http.routers.{$router}.entrypoints=websecure")
        ->and($script)->toContain("traefik.http.routers.{$router}.tls=true");
});

it('serves the edge over plain HTTP when a development APP_URL is http', function () {
    config(['app.url' => 'http://api.nukevideo.localhost']);

    $script = app(NodeService::class)->buildDeployScript($this->node, []);
    $router = ($this->router)();

    expect(Node::proxyScheme())->toBe('http://')
        ->and($script)->toContain("LINKS_TLS=0\n")
        ->and($script)->toContain("traefik.http.routers.{$router}.entrypoints=web")
        ->and($script)->not->toContain("traefik.http.routers.{$router}.tls");
});

it('keeps production on HTTPS whatever APP_URL says', function () {
    // TLS terminated in front of the API is no reason to serve the public edge over http.
    app()->detectEnvironment(fn () => 'production');
    config(['app.url' => 'http://api.example.test', 'nuke.registry' => null]);

    expect(Node::proxyScheme())->toBe('https://')
        ->and(app(NodeService::class)->buildDeployScript($this->node, []))->toContain("LINKS_TLS=1\n");
});

it('names every domain in one rule, and none when there is none', function () {
    config(['app.url' => 'http://api.nukevideo.localhost']);
    CdnDomain::create(['hostname' => 'cdn.example.org']);
    $router = ($this->router)();

    expect(app(NodeService::class)->buildDeployScript($this->node, []))
        ->toContain("traefik.http.routers.{$router}.rule=Host(`nv-cdn.delirio.org`) || Host(`cdn.example.org`)");

    CdnDomain::query()->delete();

    expect(app(NodeService::class)->buildDeployScript($this->node, []))->not->toContain('traefik.enable');
});

it('falls back to https when APP_URL states no scheme', function () {
    config(['app.url' => 'nv-api.delirio.org']);

    expect(Node::proxyScheme())->toBe('https://');
});
