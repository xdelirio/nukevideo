<?php

use App\Services\EdgeConfigService;
use App\Services\NodeService;

/**
 * The entrypoint renders the nginx template with an explicit list of variables, because the file is
 * full of nginx's own `$variables`. A `${NAME}` the list leaves out survives into the config, where
 * nginx refuses it, and the edge crashloops on the next deploy with nothing in CI to say why.
 */
it('renders every variable the edge templates name', function () {
    $entrypoint = file_get_contents(base_path('vod/entrypoint.sh'));
    // Every template the entrypoint renders, read off its own loop, and each of them on disk.
    preg_match('/^for conf in ([a-z -]+); do$/m', $entrypoint, $loop);
    $names = explode(' ', $loop[1] ?? '');
    $template = collect($names)->map(fn (string $name) => file_get_contents(base_path("vod/nginx/{$name}.conf.template")))->implode('');

    expect($names)->toContain('nginx')->toContain('to-owner')
        ->and(collect(glob(base_path('vod/nginx/*.conf.template')))->map(fn ($f) => basename($f, '.conf.template'))->sort()->values()->all())
        ->toBe(collect($names)->sort()->values()->all());

    preg_match("/^FILTER_VARS='([^']*)'/m", $entrypoint, $filter);
    preg_match_all('/\$\{([A-Z0-9_]+)\}/', $template, $named);

    $rendered = array_map(fn (string $variable) => ltrim($variable, '$'), explode(' ', $filter[1] ?? ''));

    expect(array_diff(array_unique($named[1]), $rendered))->toBe([])
        ->and($named[1])->toContain('VOD_S3_TLS_VERIFY');
});

/**
 * The manifest's file name is copied, decoded, into the request line of the edge's hop to the API.
 * While the edge matched it as "anything without a slash", a name carrying an encoded CR LF wrote
 * header lines of the viewer's choosing into that request — next to the internal secret, and
 * ahead of the real `X-Link-Token`, which let any link holder pick another link's options. The
 * pattern has to stay the API route's own: letters and digits, an optional numeric cap, the
 * extension.
 */
it('routes to the manifest API only the file names its route accepts', function () {
    $template = file_get_contents(base_path('vod/nginx/nginx.conf.template'))
        .file_get_contents(base_path('vod/nginx/edge-server.conf.template'));
    $route = collect(app('router')->getRoutes())->first(fn ($route) => $route->uri() === 'api/internal/manifests/{video}/{file}');

    expect($route->wheres['video'])->toBe('[0-9A-Za-z]{26}')
        ->and($route->wheres['file'])->toBe('[0-9A-Za-z]+(\\.[0-9]+)?\\.(mpd|m3u8)');

    // The map that sends a request to the API hop, and the location that builds its URI.
    expect($template)->toContain('"~^/[0-9A-Za-z]{26}/play/[0-9A-Za-z]+(\\.[0-9]+)?\\.(mpd|m3u8)$"  ${MANIFEST_UPSTREAM};')
        ->toContain('location ~ "^/([0-9A-Za-z]{26})/play/([0-9A-Za-z]+(?:\\.[0-9]+)?\\.(?:mpd|m3u8))$" {');

    // And nothing looser left anywhere a manifest is matched.
    preg_match_all('/play\/\[\^\/\]\+/', $template, $loose);
    expect($loose[0])->toBe([]);
});

it('keys a cached master manifest on the options it was built with, and nothing else on them', function () {
    $template = file_get_contents(base_path('vod/nginx/nginx.conf.template'));

    // One cached copy per set of options; without the key in it a viewer would be handed the
    // manifest another viewer's link asked for.
    expect($template)->toContain('proxy_cache_key "$uri$manifest_variant";')
        ->toContain('manifest_origin  "|$link_mo";')
        ->toContain('"~(^|~)mo=(?<m>[0-9a-f]{16})(~|$)"  $m;');
});

/**
 * The edge's access log is the usage meter, and it books each line to the video named in the
 * request path — which a request needs no token to choose. Logging refusals let anyone add bytes,
 * requests and an address to another tenant's video with an unsigned URL.
 */
it('meters only responses that delivered content', function () {
    $template = file_get_contents(base_path('vod/nginx/nginx.conf.template'))
        .file_get_contents(base_path('vod/nginx/edge-server.conf.template'));

    preg_match_all('/^\s*access_log\s+\/dev\/stdout\s+bandwidth[^;]*;/m', $template, $logs);

    expect($logs[0])->toHaveCount(1)
        ->and($logs[0][0])->toContain('if=$billable')
        ->and($template)->toMatch('/map \$status \$billable \{\s+200\s+1;\s+206\s+1;\s+default\s+0;\s+\}/');
});

/**
 * Everything the edge container is given ends up in its nginx config as text, and some of it comes
 * from a node's free-text environment. `VOD_CACHE_INACTIVE=30d; server { … }` used to add a server
 * that handed out the rendered config, secrets included. Each variable is checked against the
 * shape its value can have before the template is rendered — and one added to the container later
 * fails here until it is.
 */
it('checks every variable the edge is given before it reaches nginx config', function () {
    $entrypoint = file_get_contents(base_path('vod/entrypoint.sh'));
    $given = (new ReflectionClassConstant(NodeService::class, 'EDGE_ENV'))->getValue();

    // Not written into the config as text, or checked by the block that reads them.
    $checkedWhereRead = ['VOD_ALLOWED_DOMAINS', 'VOD_ALLOW_NULL_ORIGIN', 'VOD_S3_TLS_VERIFY', 'INTERNAL_API_URL', 'INTERNAL_API_SECRET'];

    foreach (array_diff($given, $checkedWhereRead) as $variable) {
        expect($entrypoint)->toMatch("/^(require|tunable) {$variable}\\s+'/m", "{$variable} reaches nginx config unchecked");
    }

    // And the checks run before anything is rendered or parsed.
    expect(strpos($entrypoint, 'require AWS_ACCESS_KEY_ID'))->toBeLessThan(strpos($entrypoint, 'split_url AWS_ENDPOINT'))
        ->and(strpos($entrypoint, 'tunable VOD_CACHE_INACTIVE'))->toBeLessThan(strpos($entrypoint, 'envsubst "$FILTER_VARS"'));
});

/**
 * A segment travels two hops when its owner on the ring is another proxy: the viewer's proxy and the
 * owner. Only the first is the meter — it is the one that delivered the bytes — and a line on the
 * owner too would bill every byte twice, to two nodes.
 */
it('meters on the proxy the viewer reached and never on the owner', function () {
    $template = file_get_contents(base_path('vod/nginx/nginx.conf.template'));

    $owner = substr($template, strpos($template, 'listen '.EdgeConfigService::PEER_PORT.' reuseport;'));
    $owner = substr($owner, 0, strpos($owner, "\n    }\n"));

    // The port the API lists the peers on and publishes is the one the owner listens on.
    expect($template)->toContain('listen '.EdgeConfigService::PEER_PORT.' reuseport;')
        ->and($owner)->toContain('access_log off;')
        ->and($owner)->not->toContain('bandwidth');
});

it('reads the viewer\'s address from Cloudflare\'s own header facing the internet, and X-Forwarded-For behind a host\'s proxy only', function () {
    // Through Cloudflare, X-Forwarded-For carries whatever a Worker put in it; the address
    // decides a token's IP binding and the meter.
    $entrypoint = file_get_contents(base_path('vod/entrypoint.sh'));
    $realip = file_get_contents(base_path('vod/nginx/cloudflare-realip.conf'));

    expect($realip)->not->toContain('real_ip_header')
        ->and($entrypoint)->toContain("printf 'real_ip_header CF-Connecting-IP;\\n'")
        ->and($entrypoint)->toMatch('/VOD_BEHIND_PROXY:-\}" = "1" \]; then\s+printf \'real_ip_header X-Forwarded-For;/');
});

/**
 * The owner's port serves the bucket unsigned: the token was checked by the proxy the viewer
 * reached. Published on the private address alone, it still answers anything on that network, so
 * it refuses a request without the key every edge derives from the shared token secret.
 */
it('serves the owner\'s cache to the edges alone', function () {
    $template = file_get_contents(base_path('vod/nginx/nginx.conf.template'));
    $toOwner = file_get_contents(base_path('vod/nginx/to-owner.conf.template'));
    $entrypoint = file_get_contents(base_path('vod/entrypoint.sh'));

    // Refused by closing the connection, which the asker counts as a failed peer and moves on
    // from: a proxy on another token secret costs its share of the ring a detour, not a 403.
    expect($template)->toMatch('/if \(\$http_x_edge_peer != "\$\{EDGE_PEER_KEY\}"\) \{\s+return 444;/')
        ->and(file_get_contents(base_path('vod/nginx/to-owner.conf.template')))->toContain('proxy_next_upstream error timeout;')
        ->and($toOwner)->toContain('proxy_set_header X-Edge-Peer "${EDGE_PEER_KEY}";')
        // Reads only: what it forwards is signed with credentials that can write to the bucket.
        ->and($template)->toMatch('/listen 8090 reuseport;.*?if \(\$request_method !~ \^\(GET\|HEAD\)\$\) \{\s+return 405;/s')
        // Hashed, so the header on the wire is not the signing key itself.
        ->and($entrypoint)->toContain("EDGE_PEER_KEY=\$(printf '%s:edge-peer' \"\$VOD_TOKEN_SECRET\" | sha256sum");
});

/**
 * The hot cache is this node's copy of what is hot here, not a second copy of the catalogue: a
 * master manifest is built per set of options under a key only the owner computes, and what this
 * node owns is already in its big cache on the same disks.
 */
it('keeps neither manifests nor its own videos in the hot cache', function () {
    $hot = file_get_contents(base_path('vod/nginx/hot-cache.conf'));
    $template = file_get_contents(base_path('vod/nginx/nginx.conf.template'));

    expect($hot)->toContain('proxy_cache_bypass $hot_bypass;')
        ->and($hot)->toContain('proxy_no_cache $hot_bypass $hot_self;')
        ->and($hot)->toContain('proxy_cache_min_uses')
        ->and($template)->toMatch('/map \$uri \$hot_bypass \{\s+"~\\\\.\(mpd\|m3u8\)\$"\s+1;/')
        ->and($template)->toMatch('/map \$upstream_http_x_edge_node \$hot_self \{\s+"\$\{NODE_ID\}"\s+1;/');
});

it('lets the edge serve TLS for no name it holds no certificate for', function () {
    $entrypoint = file_get_contents(base_path('vod/entrypoint.sh'));

    expect($entrypoint)->toContain('listen 443 ssl reuseport default_server;')
        ->and($entrypoint)->toContain('ssl_reject_handshake on;')
        ->and($entrypoint)->toContain('include $EDGE_CONFIG/servers*.conf;');
});
