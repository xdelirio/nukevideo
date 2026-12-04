<?php

namespace App\Services;

use App\Jobs\PushEdgeConfigJob;
use App\Models\CdnDomain;
use App\Models\Node;
use Illuminate\Support\Facades\Log;

/**
 * What a proxy's edge reads from outside its image, and can be given again without a redeploy:
 * the domains it serves with their certificates, and the peers it shares its cache with.
 *
 * The files live on the node under `{workdir}/edge`, mounted read-only into the edge at
 * {@see CONTAINER_PATH}. A deploy writes them before it starts the edge; afterwards
 * {@see PushEdgeConfigJob} writes them over SSH and reloads nginx, which is how a certificate
 * renewed here, a domain added in the panel or a proxy joining the fleet reaches the running
 * edges. A reload keeps every connection it has, so none of this interrupts a viewer.
 *
 * ## Why the proxies have peers
 *
 * Every domain resolves to every proxy, so the proxy a viewer lands on is a resolver's choice, not
 * ours. If each one cached what it was asked for, every popular segment would end up stored once
 * per node and fetched from the bucket once per node. Instead the proxies hash the video onto a
 * ring of the peers listed here — the same list, in the same order, on all of them — and the one
 * the ring names is the only one that caches it: the others fetch it from that peer over the
 * private network. One copy per video across the fleet, one read from the bucket.
 */
class EdgeConfigService
{
    /** Where the edge container finds these files. */
    public const CONTAINER_PATH = '/etc/nukevideo/edge';

    /** The port the edges answer each other on, on their private addresses only. */
    public const PEER_PORT = 8090;

    public function __construct(
        private SSHService $ssh,
        private SshKeyService $sshKeys,
    ) {}

    /**
     * Every file the node's edge reads, by its path under the directory.
     *
     * @return array<string, string>
     */
    public function files(Node $node): array
    {
        $files = [
            'peers.conf' => $this->peers($node),
            'servers.conf' => '',
        ];

        foreach (CdnDomain::orderBy('id')->get() as $domain) {
            if (! $domain->hasCertificate()) {
                continue;
            }

            $files["certs/{$domain->hostname}.crt"] = $domain->certificate;
            $files["certs/{$domain->hostname}.key"] = $domain->private_key;
            $files['servers.conf'] .= $this->server($domain->hostname);
        }

        return $files;
    }

    /**
     * The `server` lines of the edge's ring of owners. Identical on every proxy, because the ring
     * IS the list: nginx places each server by hashing the address as written, so two proxies
     * with a different list — or the same addresses spelled differently — would each name a
     * different owner for the same video, and both would cache it.
     *
     * A proxy that is not on the private network keeps its own cache to itself, which is what an
     * edge with nobody to share with has always done. So does one whose ring would hold only
     * itself, at its own port on loopback: one server hashes the same whatever it is called, and
     * its private address would send every request out through Docker's port relay and back.
     *
     * The node lists itself even before its first deploy has finished — it is the one being
     * deployed, and the others learn it in the push that follows — or it would send away, until
     * then, the videos it is about to own.
     */
    public function peers(Node $node): string
    {
        $own = $node->private_address;

        $ring = $own
            ? Node::meshPeers()
                ->reject(fn (Node $peer) => $peer->id === $node->id)
                ->mapWithKeys(fn (Node $peer) => [$peer->id => $peer->private_address])
            : collect();

        // A drained or switched-off node still asks the owners for what its remaining viewers
        // watch, but owns nothing itself: it is on nobody's ring, its own included.
        if ($own && $node->is_active && ! $node->is_draining) {
            $ring->put($node->id, $own);
        }

        if ($ring->isEmpty() || $ring->keys()->all() === [$node->id]) {
            return 'server 127.0.0.1:'.self::PEER_PORT.";\n";
        }

        return $ring
            ->sortKeys()
            // One failure takes a peer out for ten seconds, so a dead node costs one connect
            // timeout per worker, not one per request; the next peer on the ring answers.
            ->map(fn (string $address) => "server {$address}:".self::PEER_PORT." max_fails=1 fail_timeout=10s;\n")
            ->implode('');
    }

    /**
     * One TLS server per domain, each with its own certificate, loaded by the nginx master when
     * it starts or reloads — as root, so the keys stay readable by root alone on the node. Every
     * one includes the same server body the plain-HTTP edge uses.
     */
    private function server(string $hostname): string
    {
        $path = self::CONTAINER_PATH."/certs/{$hostname}";

        return <<<NGINX
            server {
                listen 443 ssl;
                http2 on;
                server_name {$hostname};
                ssl_certificate {$path}.crt;
                ssl_certificate_key {$path}.key;
                include /usr/local/nginx/conf/edge-server.conf;
            }

            NGINX;
    }

    /**
     * The files as the deploy scripts carry them: one line per file, its path and its contents in
     * base64, so nothing in a certificate or a config can end the variable or the line.
     */
    public function scriptVariable(Node $node): string
    {
        return collect($this->files($node))
            ->map(fn (string $contents, string $path) => $path.' '.base64_encode($contents))
            ->implode("\n");
    }

    /**
     * Writes the files to one proxy and reloads its edge, if it is running. Throws on failure:
     * nginx refusing the new files leaves the old ones loaded, and that is worth knowing.
     */
    private function push(Node $node): void
    {
        // sudo.sh first, as in a deploy: it settles $SUDO, or stops with the reason, for the
        // docker calls the reload makes.
        $script = "#!/bin/bash\nset -e\n"
            .NodeService::scriptVariables([
                'WORKDIR' => NodeService::workdir($node),
                'SERVICE_CONTAINER' => $node->serviceContainerName(),
                'EDGE_FILES' => $this->scriptVariable($node),
            ])
            .NodeService::deployScript('sudo')."\n"
            .NodeService::deployScript('edge-config')
            ."\nwrite_edge_config\nreload_edge\n";

        $this->ssh->run(
            ip: $node->sshHost(),
            user: $node->user,
            privateKey: $this->sshKeys->privateKey(),
            command: 'bash -s',
            timeout: 60,
            input: $script,
        );
    }

    /**
     * Pushes to every proxy that has an edge to reload: active ones, draining included — a drained
     * node still finishes the sessions it has — that were deployed at least once. A node that
     * fails is logged and skipped, not a reason to leave the others on the old files. Returns
     * whether every one took it.
     */
    public function pushAll(): bool
    {
        $ok = true;

        foreach (Node::proxy()->active()->deployed()->orderBy('id')->get() as $node) {
            try {
                $this->push($node);
            } catch (\Throwable $e) {
                Log::warning('Could not push the edge config to a proxy', ['node_id' => $node->id, 'error' => $e->getMessage()]);
                $ok = false;
            }
        }

        return $ok;
    }
}
