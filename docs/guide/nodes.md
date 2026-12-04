# Nodes

Nodes are remote servers that handle video encoding (workers) or content delivery (proxies). NukeVideo manages nodes via SSH and deploys Docker containers to them.

## Node Types

| Type | Purpose |
|------|---------|
| `worker` | Video encoding with FFmpeg |
| `proxy` | CMAF delivery from S3 with token validation |

## Worker Nodes

Each worker node runs one container (Horizon) that pulls encoding jobs from Redis queues. Sources are split into keyframe-aligned chunks and encoded in parallel across every worker of the fleet (x264, x265, SVT-AV1 on CPU; QSV or NVENC on a node whose `accel` is `intel` or `nvidia`), then packaged into static CMAF.

### GPU nodes

The host's GPU driver is yours to install; the deploy does the rest.

- **NVIDIA** needs driver **570 or newer** on the host (`nvidia-smi` shows it): the image's FFmpeg
  is built against NVIDIA's Video Codec SDK 13.0, and on an older driver every NVENC encoder fails
  to open. The deploy installs the NVIDIA container toolkit itself. AV1 (`av1_nvenc`) needs an
  RTX 40 series (Ada) or newer; earlier cards encode H.264 and HEVC only.
- **Intel** needs the kernel's render node (`/dev/dri/renderD128`). AV1 (`av1_qsv`) needs an Arc
  card or a Meteor Lake or newer processor.

A template whose codec the node's GPU cannot encode fails its videos at preparation, with the
encoder's own message. **Setup → Validate** in the node's menu runs a real hardware encode on the
node, which is the quickest way to know a GPU works before sending it videos (see
[Checking a node](#checking-a-node)).

### Chunk store

The workers share a scratch S3 store on their private network — RustFS, the `chunks` disk — for
everything between the primary bucket and the final package: the mirrored source, every encoded
chunk and the staged audio and subtitles. It runs on one worker, and all of them must reach it
over a private network: that traffic is the bulk of an encode, so put the store and the workers
in the same network (with a VPN such as WireGuard or Tailscale if they span providers) rather than
paying egress between them.

Its address is one setting for the whole fleet, under **Nodes → Environment → Chunk store**: an IP
or a DNS name, with `:port` when 9000 is taken on that host. The first worker you create fills it
in with its own IP. At each worker's deploy the node checks whether the address resolves to one of
its own interfaces; the one where it does runs the store, published on that address only — never
on every interface — and every worker is pointed at it. A redeploy of that worker leaves a running
store as it is, unless its address, credentials or image changed, so the other workers' transfers
are not cut.

The images the hosts share — the chunk store and Vector — are pinned to a release in
`NodeService` and pulled at deploy. Updating one is a version bump there: each host picks it up at
its next deploy, recreating the container once. To recreate one without a new version (a container
in a bad state), remove it on the host (`docker rm -f <name>`) and redeploy the node. A worker's deploy fails when no address is
set, and when the store does not answer there within two minutes (so an address that is no
worker's own is caught at deploy time, not on the first chunk). Proxies never use it. The API host does,
to clear and check the mirror when a video is retried: set `CHUNKS_S3_ENDPOINT=http://<address>`
in its `.env` (with the store's port), since it is not deployed by the panel.

The store holds the videos in flight, so it is not meant to move: change the address only with no
video processing, then redeploy every worker. Deleting the node that runs it clears the address;
the next worker created claims it, or set it by hand.

### Workers away from the store

A worker that is not on the store's private network — a machine at home, say, behind CGNAT — can
still encode chunks, which is the light part of the traffic: each one reads a window of the source
and writes back a few MB. The rest is not light. A preparation mirrors the whole source to the
store over that node's uplink, every sidecar pass reads the video's audio tracks, and packaging pulls
every chunk and pushes the package to the primary bucket. Set `CHUNKS_ONLY=true` in that node's
environment and it drains only its encode queues, leaving preparation and packaging to the workers
next to the store ([Configuration](./configuration.md)).

It still has to reach the store at the fleet's address, and its deploy checks that it does. Over
Tailscale, without publishing the store anywhere new: on the worker that runs it,
`tailscale set --advertise-routes=<store-ip>/32` and approve the route in the Tailscale admin
console; on the remote node, `tailscale set --accept-routes`. The address stays the same for every
worker, and the traffic is encrypted, which the store's own plain HTTP is not. Behind a strict
NAT Tailscale may fall back to its relays, which are too slow to keep encoders fed:
`tailscale ping <store-worker>` from the remote node should answer `via <ip>:<port>`, not
`via DERP`.

Every worker deploy installs Tailscale; joining the tailnet can be left to it too. Store a reusable
auth key under **Nodes → Access** (`PUT /api/app-settings/tailscale` with `{ "authKey": "tskey-…" }`)
and each worker deployed from then on joins, named after the node. The key is spent once per node:
the login stays on the node, so later deploys leave a joined node alone and removing the key
(`DELETE /api/app-settings/tailscale`) takes nobody off the tailnet. Once a worker has joined, the
panel records its tailnet address (`tailscaleIp`) and opens SSH to it rather than to `ipAddress`,
so the worker can close port 22 to the internet — and the API host must be on the tailnet as well,
or it can no longer reach that node. The chunk store keeps its address, so the route
advertisement above is still yours to set.

### Job Distribution

Workers are not assigned videos: they pull. `videos:dispatch` (every five seconds on the API host) admits pending videos while each hardware family — CPU, Intel, NVIDIA — has fewer videos in flight than `VIDEOS_PER_NODE` (five by default) times its active worker nodes, plus one, and a video's chunk jobs then go to its family's queue, drained by every worker of that family. GPU nodes do not drain the CPU queue. Software renditions above 1080p go to a queue of their own, `video-processing-heavy`, which every CPU worker drains with one or two processes that wait for free memory before encoding. Admission pauses for ten minutes whenever a job runs out of attempts against the primary store, so an outage there costs a wait rather than videos. How many chunks a node encodes at once is sized from its CPU cores and RAM when the container starts; `VIDEO_WORKER_PROCESSES` and `HEAVY_WORKER_PROCESSES` (CPU) or `GPU_WORKER_PROCESSES` in the node's environment override it. [Benchmarks](/guide/benchmarks) has what a production fleet encodes a day, and the measurements behind that sizing.

## Proxy Nodes

Proxy nodes run a custom nginx build that delivers the **pre-packaged CMAF** from S3. They do not repackage anything at request time. Viewers do not reach a proxy by a name of its own: every [CDN domain](/guide/cdn#cdn-domains) resolves to every proxy that is serving.

They handle:
- Terminating TLS for every CDN domain, on ports 80 and 443 of their own — no reverse proxy sits in front of the edge, unless the host already runs one (see [Network and firewall](/guide/cdn#network-and-firewall))
- Validating Akamai-style stream tokens
- Reading packaged segments from S3 using AWS authentication
- Caching each video once for the whole fleet, on the proxy that owns it, plus a small in-memory cache of what is hot on each node (see [One cache for the fleet](/guide/cdn#one-cache-for-the-fleet))
- Cloudflare real-IP resolution
- Shipping access-log bandwidth to the API via Vector.dev


### Cache disks

A proxy node is dedicated hardware: a small NVMe (or a mirrored pair) for the operating system, and every other disk for the segment cache. The deploy provisions those disks itself — you do not prepare a filesystem or point the node at one.

What a deploy does with the host's disks:

- **Disks holding the system** — anything with a mountpoint or swap on it, including the members of a RAID or LVM volume that is mounted — are never formatted, and nothing on them is ever touched (the last point below is the one thing a deploy may add to one). This is how the OS disks are recognised, not by their bus: a cache disk may be NVMe too.
- **Disks already carrying the cache** (the `nukevideo` filesystem label, or a member of the `nukevideo-cache` array) are mounted as they are. A redeploy — which is how a node is updated — keeps the cache warm.
- **Every other disk** is formatted into the cache pool, mounted at `/var/lib/nukevideo/cache`, and how depends on the kinds of disk the node has:
    - **One kind** — all spinning, or all SSD/NVMe: one mdadm **RAID 0** across all of them (plain XFS when there is only one). RAID 0 because the cache is a copy of what S3 holds — redundancy would cost capacity and write amplification for nothing — and because one spindle cannot feed a 10 Gbps port. Disks of different sizes lose nothing: Linux md stripes them by zones.
    - **A mix** — say 2 SSDs and 2 HDDs, or 15 HDDs and 2 NVMe: two tiers. The spinning disks make a RAID 0 that is the pool's capacity; the SSD/NVMe disks make a second one that LVM's **dm-cache** puts in front of it, so the blocks read most — the segments being watched — are served from flash and the long tail from disk. Striping the two kinds together would make every read wait for the slowest disk, which is why they are not. The cache is *writethrough*: everything is also on the spinning tier, so losing the fast tier costs speed, never the pool. Its capacity holds copies, so the pool's size is the spinning tier's. A kernel without dm-cache (some stripped cloud kernels) gets one RAID 0 of every disk instead, and the deploy says so.
    - The kind is what the kernel reports for the disk (`/sys/block/*/queue/rotational`); a partition shared with the OS is as fast as its disk.
- **A system disk with unpartitioned space** is offered as *shared*. This is the host with nothing but HDDs — two of them, say, one free and the other holding the OS on a fraction of its capacity. Ticked, the deploy appends one partition over that space and uses it as a pool member next to the whole disks (or as the whole pool, on a host with a single disk). Nothing that exists on the disk is moved, shrunk or reformatted, which is also the requirement: **leave the space unpartitioned when you install the OS** — a 50 GB root and the rest of the disk untouched. What is not offered: a root filesystem that spans the disk, free space inside an LVM volume group, less than 50 GB (the edge would use only half of it), an MBR partition table (GPT only), and a disk that is whole a member of a mirror — software or firmware RAID over entire disks, where the partition table belongs to the array and not to the disk. A mirror built from *partitions* of both disks, with space left after them, is offered on both.

The panel lists those disks, with whatever it found on them, and asks before the deploy runs. In production everything the cache can use comes ticked — the spare disks and the free space of the system disks — so a node's whole storage goes to work; untick one to leave it alone. A shared disk's partition takes all the space the OS could still have grown into, and the cache's I/O lands on the disk the system runs from: untick it if that disk should stay quiet. The node looks at its disks again when the deploy runs, and refuses to go on if one ticked as shared no longer is a system disk with room to spare — it is never formatted instead. A host that already has a pool keeps it, and is offered one thing only: **SSD/NVMe space for its fast tier**, when the pool has one — a new SSD, or the free space left on a system SSD after shrinking its root. The fast tier is a cache, so it is rebuilt with the new space without touching the pool: the deploy detaches it, makes one RAID 0 of the old fast devices and the new ones, and attaches it again. Nothing the pool holds is lost; the fast cache starts empty and refills from it over the next hours. Nothing is ticked for this by default — every redeploy of the node shows the list, and growing the fast tier carves the OS disk and starts the SSD cache cold, so it is a choice made on purpose. The same offer stands when the pool has lost its fast tier (a dead SSD, a grow cut short): ticking SSD space then gives it one back. Every other disk is left alone: a spinning disk would mean rebuilding the pool. A host without a single spare disk, and with no room on its system disks, caches into a docker volume on the OS disk, capped at 10 GB, and the deploy says so.

The edge then sizes its cache to the pool when it starts: everything but a reserve of 3 % (at least 20 GB) becomes `max_size`, the reserve becomes `min_free`, and the keys zone is sized for the number of segments the pool can hold. Nothing about the cache is configured by hand, and beyond dropping a segment nobody has played for 30 days, nothing expires by the calendar — eviction is the LRU's job.

**Reading the numbers.** The nodes page shows, per proxy and for the last week, the cache hit ratio by bytes, what the node served and what was fetched from S3 to serve it (`GET /api/analytics/edges?from&to`, admin only). A proxy's figures are those of the requests its viewers made: their segments are cached on whichever proxy owns each video ([One cache for the fleet](/guide/cdn#one-cache-for-the-fleet)), so the ratio describes the fleet's pools as seen through that node, and the origin bytes are what its videos' owners fetched for it. Downloads and manifests never enter the cache and are left out of the ratio. A ratio that holds while the pools fill is the cache doing its job; a ratio that falls with full pools means the working set outgrew the disks — add disk, or add a node so each one owns less of the catalogue. A low ratio with empty pools is a cold cache: a fresh deploy, a rebuilt pool, or a node that just joined the ring.

**When a node's pool is full** nothing breaks: nginx evicts the least recently played segments to make room, and the hit ratio is the only thing that drops. Grow the pool or add another proxy node; do not deactivate the full one, which would only move its videos, cold, onto the others.

**A dead disk** takes the whole pool with it. The node keeps serving — every request is a miss until the disk is replaced and the node redeployed, which builds a new pool. A dead disk of the fast tier only slows the node down; it is replaced the same way. An unclean shutdown can leave the fast tier's cache metadata failing LVM's check, and LVM then refuses to activate the pool at boot. The pool itself is intact — the cache is writethrough, so the spinning tier holds every block — and the deploy installs `nukevideo-cache-boot.service`, which runs before docker on every boot: it waits up to a minute for the disks, drops a cache that will not activate (or a fast tier whose SSD is gone) and mounts the pool off the spinning tier, so the edge starts on its pool rather than on the OS disk. It never formats or attaches anything: the node serves without its SSD cache until the next deploy attaches a fresh one. Its log is `journalctl -u nukevideo-cache-boot`; when it could not bring the pool up, the edge starts capped at 10 GB on the OS disk and says so in its own log. To rebuild a pool on purpose (to add a spinning disk, for instance), stop the edge, `umount /var/lib/nukevideo/cache`, `vgremove -f nukevideo_edge` if the pool is tiered, `mdadm --stop` each array (`/dev/md/nukevideo-cache`, `/dev/md/nukevideo-fast`), wipe the label from each member with `wipefs -a` — the partition, for a shared disk, never the disk — and redeploy; the panel will offer them again. A deploy that was interrupted halfway is picked up where it stopped: a partition it carved but never formatted is offered again, an array it created but never formatted is formatted, and a tiered pool missing its volume group, its volume or its cache gets the steps that are missing.

**From a development panel** the list comes with nothing ticked: a development deploy's target is often the developer's own machine, where an unmounted disk is a backup, not a spare. Tick what you mean to wipe; with nothing ticked the edge caches into a docker volume.

### Cloudflare Real IP

The proxy resolves the real client IP when a request comes through Cloudflare (a [proxied domain](/guide/cdn#dns)) or through a reverse proxy of the host's own:

- **Facing the internet**, it believes only Cloudflare's IPv4 and IPv6 ranges, and reads `CF-Connecting-IP`, which Cloudflare sets itself. Not `X-Forwarded-For`: through Cloudflare that header can carry whatever a Worker put in it, and the address decides a token's IP binding and the meter.
- **Behind a reverse proxy of the host's own** (one holding port 80 in front of the edge), it also believes Docker's internal networks (`172.16.0.0/12`, `10.0.0.0/8`) and reads `X-Forwarded-For` with `real_ip_recursive on`, which resolves the client IP however many trusted proxies are in the chain. An edge facing the internet does not: a viewer whose connection Docker relays — over IPv6 on a daemon without IPv6 NAT, for one — arrives from the bridge's gateway, and could otherwise pick their own address with a header.

### Scaling delivery

Every proxy node shares the token secret and serves every CDN domain, so any of them can serve any link, and the DNS spreads viewers across all of them: the domains resolve to the **serving set** — every proxy that is active, not draining and answering the health probe (see [DNS](/guide/cdn#dns)). Behind them, the proxies on the private network share one cache: each video is stored on the one proxy a consistent hash ring names, and the others fetch it from there, so the fleet's traffic to S3 stays roughly what the catalogue churns however many nodes there are. Adding a node adds its egress to the fleet's at once, and moves about 1/(N+1) of the videos onto its disks, cold. See [One cache for the fleet](/guide/cdn#one-cache-for-the-fleet).

**Draining.** Toggle it on a node before maintenance or before taking it out for good. Its addresses leave every domain's DNS, and its place on the ring goes to its neighbours, which take over the videos it owned (cold). The node goes on serving the connections it has; any other proxy validates the same links, so a player that reconnects carries on there. Give it a few minutes — the records' one-minute TTL, then the players' open connections — before stopping it; stopping, by contrast, takes its containers down at once. Without a Cloudflare token, remove its address from the records yourself.

**Health.** `nodes:probe` runs every minute on the API host and asks every active proxy directly, at its own IP, for `https://{primary domain}/healthz` — the name and the certificate a viewer would get (plain `http://` on a plain-HTTP installation) — or `http://{ip}/healthz` while there is no primary domain the edges can serve yet (none exists, or on HTTPS its certificate has not been issued). The edge answers with a header carrying its own node id, and only that counts as alive — a 404 from some other reverse proxy, a refused handshake or somebody else's site at the address all count as silence; a probe waits 5 seconds. After three consecutive failures the node is marked **unhealthy** in the panel and leaves the DNS; the first good probe puts it back, as does a successful deploy or start. Sessions already on a node that dies have to reconnect; this is for the next ones. Should every proxy look dead at once, the DNS assumes the probe is wrong rather than the fleet and keeps every active node.

An edge from before `/healthz` existed fails the probe and drops out of rotation: redeploy it.

## Managing Nodes

### Prerequisites

**The SSH user.** The deploy runs over SSH with no terminal, so whatever it needs root for
(installing Docker, enabling the service, the cache-disk setup on a proxy) has to work without a
password prompt. Either:

- connect as `root` (with `PermitRootLogin prohibit-password` and the key below in
  `/root/.ssh/authorized_keys`) — the usual choice on a server, and what production is expected
  to use; or
- a dedicated user with passwordless sudo:
  `echo 'nukevideo ALL=(ALL) NOPASSWD: ALL' > /etc/sudoers.d/nukevideo` (mode `0440`).
  Membership of the `sudo` group alone is not enough: that rule asks for a password.

The deploy adds the user to the `docker` group itself. Note that this group is root-equivalent —
anyone in it can start a privileged container over the host filesystem — so a restricted user
buys no isolation over root here; it only satisfies a "no root login" policy. The script checks
`sudo -n` first and aborts with the fix if the host would have prompted.

**The packages.** The deploy installs what it needs and the host lacks — Docker, `curl`, and on a
proxy `mdadm`, `xfsprogs` and `fdisk` for the cache disks — with `apt-get`, refreshing the package
lists first, so a fresh Debian or Ubuntu image needs nothing prepared. On any other distribution
install those yourself: the deploy stops and names what is missing rather than going on without it.

**The images.** A node never builds; it pulls `nukevideo` / `nukevideo-proxy` at the tag the
panel decides: the released version in production, `node-dev` in development. For a development
node, build that tag from the checkout first with `bin/push-node-dev`: on the node's own machine
that is all, for another machine pass `user@host` to load it there over SSH, or set
`DOCKER_REGISTRY` to push and pull it through a registry. Then deploy; repeat after every change
you want the node to run.

**The database and Redis.** Workers read and write both, so they must reach them over the network:
see [Database and Redis for the nodes](#database-and-redis-for-the-nodes). Proxies use neither.

**The SSH key.** The panel connects to every node with one key, kept under Nodes → Access
(`PUT /api/app-settings/ssh-key`). Generate it there, copy the public key it shows and add it to
`~/.ssh/authorized_keys` of the SSH user on each node — the same line on every node. A pair made
elsewhere can be imported by its private half alone; the public key is derived from it. To
replace the key on a running fleet, **Rotate** installs the new key on every node with the old
one before switching, so the panel never loses access — see [Rotate the SSH Key](/api/nodes#rotate-the-ssh-key).

### Database and Redis for the nodes

A deploy hands every worker the API host's own `DB_HOST`, `DB_PORT`, `REDIS_HOST`, `REDIS_PORT`
and passwords. That works when those already name an address the workers can reach (a managed
database, or one your platform publishes on the network). With `compose.prod.yml` they do not:
`db` and `redis` only resolve inside that stack, and it publishes neither port. Two steps:

1. **Publish both on the host's private address**, and nowhere else: add to `compose.prod.yml`
   ```yaml
   db:
     ports: ["10.0.0.5:3306:3306"]
   redis:
     ports: ["10.0.0.5:6379:6379"]
   ```
   with your host's private IP. Never `0.0.0.0` or a public IP: these are the job queue and every
   credential the panel stores. Redis always runs with `REDIS_PASSWORD` under `compose.prod.yml`.
2. **Point the workers at that address** under **Nodes → Environment**, which overrides what the
   deploy copies from the API host:
   ```
   DB_HOST=10.0.0.5
   REDIS_HOST=10.0.0.5
   ```
   (`DB_PORT` / `REDIS_PORT` too, if you published other ports). The API keeps using `db` and
   `redis` inside the stack. Redeploy the workers for it to take effect.

Workers on another network than the API host reach it the same way over a VPN (WireGuard,
Tailscale), with the VPN address in both places.

### A worker on the API's own server

One server is enough to upload and encode: create a worker node with that server's own private IP
and deploy it like any other. It reaches the database and Redis at the address above, and its chunk
store takes port `9000` on that address, so leave the port free or set another under **Nodes →
Environment → Chunk store**. The panel still connects over SSH, to the same machine, so the SSH key
goes into that server's own `authorized_keys`. Encoding then shares the CPU with the API, which is
fine for trying NukeVideo out or a small catalogue.

Playback still needs a [proxy node](#proxy-nodes), and a proxy wants ports `80` and `443` for
itself, which the API's own reverse proxy usually holds: put it on a second machine.

### Creating a Node

```
POST /api/nodes
{
  "name": "worker-us-east-1",
  "ipAddress": "203.0.113.10",
  "user": "root",
  "type": "worker"
}
```

A proxy has no hostname of its own: links point at the [CDN domains](/guide/cdn#cdn-domains), which name the whole fleet. What it takes is an optional `privateAddress`, its address on the network the proxies share, where the others fetch the videos it owns ([One cache for the fleet](/guide/cdn#one-cache-for-the-fleet)); it must be an address of that host. The `ipAddress` is the one the domains' records point at, so on a proxy it should be public. See [Create Node](/api/nodes#create-node) for every field.

A worker that cannot be reached over SSH (behind NAT, say) can install itself instead: **Setup → Install**
in the node's menu generates a one-time `curl … | bash` command to run on the machine — see
[Bootstrap Command](/api/nodes#bootstrap-command).

### Domains, DNS and certificates

Before the first proxy serves anything, store a Cloudflare API token under **CDN →
Cloudflare**, then add a CDN domain: the token keeps every domain's records pointing at the
proxies and answers the DNS challenge of the certificates the API issues for them, and a domain
added before it gets its certificate at the next hourly `cdn:certificates` run once the token is
saved, or at once with its **Issue certificate now** action. Until the token is there, each
domain's issuance fails with the reason in `certificateError`. Neither is per node.
See [CDN domains](/guide/cdn#cdn-domains), [DNS](/guide/cdn#dns) and
[Certificates](/guide/cdn#certificates).

### Deploying, starting and stopping

A node has three actions, in its menu on the nodes page: **Deploy**, **Start** and **Stop**. They
run in the background — close the tab and nothing stops. **Logs** (next to Add Node, or in a
node's menu) shows the output of the latest operation, of any node or of the one picked; the
history of every operation is in the **Activity Log**. A node runs one operation
at a time.

- **Deploy** installs what the node needs, pulls the image and recreates the containers. It is also
  how a node is updated. On a production worker it waits for the running jobs to finish (up to 11
  minutes; development and staging do not wait); **force** kills them instead, and they are picked
  up again about 31 minutes later. On a proxy the gap is the edge's own startup, a second or two
  that players ride out on their buffer; the deploy fails if the new edge does not answer
  `/healthz`. The deploy writes the domains, certificates and peers to the node before the edge
  starts; once it has succeeded it queues a push of the edge config to every proxy, which tells
  the other edges about the node, and that push ends with a DNS sync that puts the node into every
  domain's records — so the DNS lines are in the application log, not in the deploy's. Those files
  change later without a redeploy: a new certificate (which is also how a new domain arrives), a
  domain removed and a proxy joining or leaving are pushed to every proxy over SSH and picked up with an nginx reload, which keeps open
  connections. Deploying a stopped node starts it.
- **Stop** takes the node out first — no new videos on a worker; out of the DNS and the ring on a
  proxy — then stops its
  containers, gracefully or, with force, at once. The containers stay stopped across reboots.
- **Start** brings a stopped node back.

To update the fleet, select the nodes and **Deploy selected**. Stopped nodes are left out. Workers deploy all at once (encoding
waits meanwhile); proxies deploy one at a time, and the first one that fails cancels the rest, so a
broken image never takes more than one edge down. A fleet deploy never formats a disk: adding one to
a proxy's cache pool is a deploy of that node alone.

### Checking a node

**Setup → Validate** (`POST /api/nodes/{id}/validate`) runs a set of checks over SSH — Docker, the Docker
network, the node's running containers, free disk, plus a test encode on a GPU node and the cache
pool on a proxy — and reports each one as `ok` or `error` with its output. How many videos are
waiting, running or failed is `GET /api/analytics/queue`.

## API Endpoints

| Method | Endpoint | Description | Auth |
|--------|----------|-------------|------|
| `GET` | `/api/nodes` | List all nodes | Admin |
| `POST` | `/api/nodes` | Create a node | Admin |
| `GET` | `/api/nodes/{id}` | Get a node | Admin |
| `PUT`/`PATCH` | `/api/nodes/{id}` | Update a node | Admin |
| `DELETE` | `/api/nodes/{id}` | Delete a node and its containers | Admin |
| `POST` | `/api/nodes/{id}/validate` | Run the health checks | Admin |
| `GET` | `/api/nodes/{id}/cache-disks` | What a deploy would do to a proxy's disks | Admin |
| `POST` | `/api/nodes/{id}/bootstrap-token` | One-time install command (workers) | Admin |
| `POST` | `/api/nodes/{id}/deploy` | Deploy a node | Admin |
| `POST` | `/api/nodes/{id}/start` | Start a node | Admin |
| `POST` | `/api/nodes/{id}/stop` | Stop a node | Admin |
| `POST` | `/api/nodes/deploy` | Deploy several nodes | Admin |
| `GET` | `/api/node-operations` | List operations | Admin |
| `GET` | `/api/node-operations/{id}/lines` | An operation's output | Admin |
| `GET` | `/api/node-operations/{id}/stream` | An operation's output, as Server-Sent Events | Admin |
| `GET`/`PATCH` | `/api/node-environment` | The fleet's environment and chunk store address | Admin |
