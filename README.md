<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/public/brand/logo-full-dark.svg">
  <img src="docs/public/brand/logo-full.svg" alt="NukeVideo" width="320">
</picture>

**Open-source, self-hosted video processing & delivery engine.**

Upload → transcode with FFmpeg → package once to CMAF → stream adaptive HLS/DASH with token auth.
Ship a video backend without gluing together FFmpeg scripts, a packager, storage, and a CDN yourself.

[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)
[![Laravel](https://img.shields.io/badge/Laravel-PHP%208.5-FF2D20?logo=laravel&logoColor=white)](https://laravel.com)
[![Vue 3](https://img.shields.io/badge/Vue-3-4FC08D?logo=vuedotjs&logoColor=white)](https://vuejs.org)
[![Docker](https://img.shields.io/badge/Docker-ready-2496ED?logo=docker&logoColor=white)](https://www.docker.com)

</div>

> [!WARNING]
> NukeVideo is under active development. APIs, database schemas, and configuration may still change between releases. Pin a tagged image (`chikenare/nukevideo:vX.Y.Z`) if you run it in production.

---

## What it does

NukeVideo is the **core engine**, not a finished product with its own frontend. It exposes an API and an admin panel so you can plug video upload, encoding, and adaptive streaming into your own application.

```
Upload → S3 → Encode (chunked, parallel) → Package (CMAF) → Deliver (HLS/DASH)
```

1. A file is uploaded straight to **S3** via multipart upload (Uppy, client-side signed).
2. The API completes the upload and creates the video. No bucket notification is needed, so any S3-compatible store works.
3. **Worker nodes** split the source into chunks and transcode them in parallel with **FFmpeg** (AV1 / H.264), picking the CRF per rendition from a **VMAF probe** to hit a target quality.
4. **shaka-packager** packages each rendition **once** into static **CMAF** — the same segments serve both HLS and DASH. Subtitles are packaged as CMAF too.
5. Content is delivered as adaptive **HLS/DASH** with time-limited **token authentication** from **self-hosted proxy nodes**.

## Features

- **🎞 Multi-codec encoding** — AV1 (SVT-AV1) and H.264/H.265 via FFmpeg, with reusable encoding templates (resolutions, bitrates, codecs, multi-output fallbacks).
- **🎯 Per-title VMAF CRF** — probes sample windows of each source, measures VMAF, and interpolates the CRF needed to hit a target quality per rendition instead of a fixed CRF for everything.
- **📦 Package once, stream everywhere** — shaka-packager writes static CMAF; one set of segments feeds both HLS and DASH (plus CMAF subtitles), so no on-the-fly repackaging.
- **⚡ Distributed, chunked processing** — scale by adding worker nodes; sources are chunked and encoded in parallel, and jobs auto-distribute to the least busy node.
- **🚚 Self-hosted delivery** — run your own **proxy nodes** (custom nginx, token validation, S3-backed, edge caching). No third-party edge.
- **🔐 Token-based access control** — Akamai-style stream tokens, validated at the edge.
- **🗄 S3-compatible storage** — AWS S3, MinIO, RustFS, iDrive e2, or any S3 API (transfers via `s5cmd`).
- **📊 Bandwidth & usage analytics** — Vector.dev ships edge access logs to the API; usage is tracked per video and per IP.
- **🔌 RESTful API + admin panel** — Sanctum auth (SPA sessions + API tokens), webhooks, node management over SSH, and a Vue 3 admin SPA.

## Tech stack

| Layer | Technology |
|-------|-----------|
| API | Laravel (PHP 8.5) in production |
| Admin panel | Vue 3, TypeScript, Vite |
| Queue | Redis + Laravel Horizon |
| Database | MariaDB 11 (MySQL-compatible) |
| Encoding | FFmpeg (SVT-AV1, x264/x265) + VMAF |
| Packaging | shaka-packager (static CMAF) |
| Delivery | Self-hosted proxy nodes (nginx) |
| Storage | S3-compatible (AWS, MinIO, RustFS, iDrive e2) via `s5cmd` |
| Analytics | MariaDB + Vector.dev |
| Routing | Traefik (local development only; proxy nodes terminate TLS themselves) |
| Infra | Docker |

## Architecture

```
                         ┌──────────────┐
   Browser ──upload────> │  S3 storage  │ <──── originals + packaged CMAF
                         └──────┬───────┘
                                │ webhook
                         ┌──────┴───────┐
                         │     API      │  Laravel · Horizon · admin panel
                         └──────┬───────┘
              ┌────────────────┼────────────────┐
        ┌─────┴─────┐    ┌─────┴─────┐    ┌──────┴──────┐
        │  Worker   │    │   Redis   │    │   MariaDB   │
        │  nodes    │    │  (queue)  │    │ (+analytics)│
        │ FFmpeg +  │    └───────────┘    └─────────────┘
        │  shaka    │
        └───────────┘

   Delivery:
     Proxy nodes  →  nginx + token validation  →  S3   →  Client
```

## Quick start (development)

Everything runs in Docker. Dev uses `compose.yml`, whose Traefik routes every service under `*.nukevideo.localhost` (no `/etc/hosts` edits needed; port 80 must be free).

```bash
git clone https://github.com/xdelirio/nukevideo.git
cd nukevideo

cp .env.example .env   # then set AWS_ENDPOINT to http://<your LAN IP>:9000, see the guide
docker compose up -d --build   # also installs the dependencies, sets APP_KEY and migrates
```

Encoding and playback need a worker and a proxy node, deployed over SSH as in production; the guide's [Nodes in development](docs/guide/getting-started.md#nodes-in-development) walks through it. The [Getting Started guide](docs/guide/getting-started.md#local-env) has the details: `.env.example` works for the development stack as it is apart from `AWS_ENDPOINT`, and compose's `rustfs-init` creates the bucket with its CORS.

Then open:

| Service | URL |
|---------|-----|
| Admin panel | http://nukevideo.localhost |
| API | http://nukevideo.localhost/api |
| Docs | http://docs.nukevideo.localhost |
| Adminer (DB) | http://adminer.nukevideo.localhost |
| RustFS console | http://s3-ui.nukevideo.localhost |
| RedisInsight | http://redis.nukevideo.localhost |
| Traefik dashboard | http://localhost:8080 |

**First login:** with no user yet, the panel shows a setup screen instead of the login, and the account created there is the administrator, in development as in production.

## Production

Production images are built and pushed to Docker Hub on every `v*` git tag (`chikenare/nukevideo`, `chikenare/nukevideo-proxy`), for `linux/amd64` and `linux/arm64`.

`compose.prod.yml` pulls those images and runs the core stack: API, Horizon, scheduler, MariaDB and Redis. The API image also serves the admin panel at the root of `APP_URL`.

```bash
cp .env.example .env      # APP_ENV=production, APP_DEBUG=false, APP_KEY, DB/Redis, S3, secrets...
TAG=vX.Y.Z docker compose -f compose.prod.yml up -d          # migrations run on start
```

Storage is not set in the panel: the bucket goes in `.env` (`AWS_*`) before the first start, and the bucket itself needs a CORS rule for uploads ([S3 storage](docs/guide/configuration.md#s3-storage)).

Open `APP_URL` and create the administrator account: with no user yet, the panel shows a setup screen instead of the login. Then, from the panel:

1. **Add worker nodes**: register a server with an SSH key and deploy the worker image; workers pull encoding jobs from the queue.
2. **Set up a CDN domain**: a Cloudflare API token under **CDN → Cloudflare**, then a domain under **CDN → Domains**. The API keeps its DNS records and issues its certificate.
3. **Add proxy nodes**: deployed over SSH like workers, they serve every CDN domain (see below).

The [production section of the guide](docs/guide/getting-started.md#production) walks through the `.env` checklist (HTTPS cookies, secrets) and hosting the panel on its own domain if you prefer; [Configuration](docs/guide/configuration.md) is the full environment reference.

## Delivery: proxy nodes

NukeVideo packages everything to static CMAF on S3, so delivery is just "serve those files with token auth + caching." That is the job of **self-hosted proxy nodes**: a custom nginx build that terminates TLS, validates stream tokens, fetches packaged segments from S3 with AWS auth, caches them at the edge (manifests for 30 seconds), and supports Cloudflare real-IP. Managed and deployed from the admin panel over SSH.

Viewers reach them through **CDN domains** you own, not a name per server: every domain resolves to every serving proxy, and the proxies share one cache over a private network. The API keeps the domains' records and certificates itself, through a Cloudflare API token, so a domain for the CDN has to live in a Cloudflare zone. See [CDN & Delivery](docs/guide/cdn.md).

## Documentation

Full docs (VitePress) live in [`docs/`](docs/) and cover the processing pipeline, encoding templates, nodes, streaming, CDN, and the API reference. Run them locally at http://docs.nukevideo.localhost, or:

```bash
docker compose exec nukevideo-docs pnpm run docs:dev   # if not already up via compose
```

## Contributing

Issues and pull requests are welcome; see [CONTRIBUTING.md](CONTRIBUTING.md). Please open an issue to discuss substantial changes first.

## Security

Please do not report vulnerabilities in public issues. See [SECURITY.md](SECURITY.md) for how to report one privately.

## License

Released under the [MIT License](LICENSE), except the three third-party nginx modules in
[`vod/modules/`](vod/modules/README.md), which are AGPL-3.0. The `nukevideo-proxy` image compiles
them into its nginx and is therefore distributed under the AGPL; its source is this repository at
the release's tag.
