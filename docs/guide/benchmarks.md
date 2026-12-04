# Benchmarks

What NukeVideo does on real hardware: a week of one production fleet, the encoder measurements
behind the worker sizing, and what running it taught us. Every number here was measured, with its
date. NukeVideo is still young, and so is this page: these come from one fleet and one workload,
so read them as a reference point, not a promise.

Everything below is software AV1 (SVT-AV1). The other encoders NukeVideo supports — x264, x265,
QSV and NVENC — have not been benchmarked yet.

## The production fleet

Four CPU workers, all drawing on one backlog that never ran dry during the week below (thousands of
videos were always pending), so these are capacity figures, not demand.

| Node | CPU | Threads | RAM | Role | Encodes at once |
|------|-----|---------|-----|------|-----------------|
| Node 1 | AMD EPYC 9654 (96 cores) | 192 | 125 GB | Full worker; also hosts the chunk store | 38, plus 2 above 1080p |
| Node 2 | AMD EPYC 9654 (96 cores) | 192 | 125 GB | Full worker | 38, plus 2 above 1080p |
| Node 3 | 2× AMD EPYC 7663 (56 cores each) | 224 | 123 GB | `CHUNKS_ONLY`, ~70 ms from the chunk store over a VPN | 40, plus 2 above 1080p |
| Node 4 | AMD Ryzen 9 9950X (16 cores) | 32 | 60 GB | `CHUNKS_ONLY`, ~70 ms from the chunk store over a VPN | 10, plus 2 above 1080p |

RAM is what the operating system reports. Nodes 1–3 run the auto-sized `VIDEO_WORKER_PROCESSES`;
Node 4 sets it to 10 by hand, above its auto value of 6. Every encode runs at four threads. The
API runs with `VIDEOS_PER_NODE=5`, and the two full workers pass 12 audio tracks at once each
(see [Audio passes](#audio-passes)).

### The workload

Two templates, both AV1 in 10-bit at preset 6 with variance boost and a per-title CRF:

| Template | Share of videos | Average length | Ladder | Target VMAF |
|----------|-----------------|----------------|--------|-------------|
| Live action | 91% | 52 min | 2160p, 1080p, 720p | 93, 93, 92 |
| Animation | 9% | 25 min | 2160p, 1080p, 720p | 94, 94, 93 |

A rendition taller than the source is skipped, and almost every source was 1080p, so a video got
two renditions on average: 1080p and 720p. Audio is Opus, stereo at 128 kbps plus 5.1 at
256 kbps for each audio track of the source: 4.2 audio renditions per video on average, and
films with five dubbed tracks or more were common.

### A week of output

Videos completed per day, 25 November to 2 December 2026. A *window* is one keyframe-aligned
slice of the source; each window is encoded once per rendition, which is a *chunk encode*.

| Day | Videos | Average length | Hours of content | Windows | Chunk encodes |
|-----|--------|----------------|------------------|---------|---------------|
| Nov 25 | 882 | 44 min | 640 | 155,756 | 311,512 |
| Nov 26 | 715 | 63 min | 747 | 167,424 | 335,194 |
| Nov 27 | 874 | 56 min | 822 | 176,650 | 351,543 |
| Nov 28 | 909 | 51 min | 779 | 173,757 | 347,452 |
| Nov 29 | 744 | 45 min | 561 | 128,902 | 256,944 |
| Nov 30 | 932 | 43 min | 671 | 149,620 | 297,304 |
| Dec 1 | 885 | 51 min | 755 | 170,334 | 340,296 |
| Dec 2 | 943 | 48 min | 758 | 189,842 | 378,569 |
| **Average** | **860** | **50 min** | **717** | **164,036** | **327,352** |

That is about 30 hours of content encoded per hour of wall clock, into two AV1 renditions each,
or some 13,600 chunk encodes an hour across the fleet. Windows averaged 16 seconds: their length
is planned per video from how fast its renditions encode, between 8 and 300 seconds.

Videos per day follows video length more than anything else: the day with the longest videos
(Nov 26) completed the fewest. Compare fleets by hours of content or chunk encodes, not videos.

## Encoder benchmarks

Measured on 6 November 2026 with NukeVideo 2.0.26 (SVT-AV1 4.2), on Nodes 3 and 4 taken out of
the fleet, with the pipeline's own chunk arguments: preset 6, 10-bit, variance boost, 20-second
windows. The sources were two 1080p clips, one live action and one animation, and a 4K HDR film
(3840×1606, HEVC 10-bit PQ). Run-to-run noise was about 5%.

### One encode alone

Node 3, nothing else running. `lp` is SVT-AV1's level of parallelism, what NukeVideo sets from the
threads per encode.

| Output | `lp` | Peak RAM | Speed | Cores used |
|--------|------|----------|-------|------------|
| 720p | 2 | 1.1 GB | 31 fps | 4.3 |
| 720p | 3 | 1.2 GB | 44 fps | 6.7 |
| 720p | 4 | 1.6–2.0 GB | 59–72 fps | 9.9–10.5 |
| 720p | 6 | 2.4–2.9 GB | 96–104 fps | 14.6–16.8 |
| 1080p | 2 | 2.2 GB | 16 fps | 4.1 |
| 1080p | 3 | 2.8 GB | 27 fps | 7.2 |
| 1080p | 4 | 3.2–3.7 GB | 40–41 fps | 11.1–11.3 |
| 1080p | 6 | 4.5–5.1 GB | 49–59 fps | 14.5–17.4 |
| 4K (3840×1606) | 4 | 9.3 GB | 16 fps | 12.6 |
| 4K (3840×1606) | 6 | 14.1 GB | 23 fps | 18.9 |

SVT-AV1 4.2 accepts `lp` from 0 to 6: higher values behave as 6, and measured the same.

### A node full of encodes

A mix of 720p and 1080p chunks, kept topped up for five minutes. Throughput is the output pixels
of every chunk that finished in that time, per second.

**Node 3** (224 threads, 123 GB):

| Encodes × `lp` | Throughput | Peak RAM |
|----------------|------------|----------|
| 24 × 6 | 450 Mpix/s | 75 GB |
| 32 × 6 | 481–528 Mpix/s | 100–103 GB |
| 40 × 4 | 531–538 Mpix/s | 79–84 GB |
| 48 × 3 | 531 Mpix/s | 79 GB |
| 38 × 4, plus one 4K | 504–525 Mpix/s | 100–105 GB |
| 36 × 4, plus two 4K | 508 Mpix/s | 101 GB |

**Node 4** (32 threads, 60 GB):

| Encodes × `lp` | Throughput | Peak RAM |
|----------------|------------|----------|
| 6 × 4 | 206 Mpix/s | 20 GB |
| 8 × 4 | 199 Mpix/s | 24 GB |
| 10 × 3 | 210 Mpix/s | 21 GB |
| 12 × 3 | 206 Mpix/s | 26 GB |
| 6 × 4, plus two 4K | 189 Mpix/s | 38 GB |

Throughput flattens once there are about five threads per encode, and more encodes at a lower `lp`
reach the same throughput as fewer at `lp` 6 with a fifth less memory. That is where the
defaults come from: four threads per encode, one encode per five cores, and renditions above 1080p
on a queue of their own with one or two processes, since a 4K encode holds 9–14 GB. Per thread,
the desktop Zen 5 of Node 4 (6.4 Mpix/s) did well over twice what the server Zen 3 of Node 3
did (2.4 Mpix/s).

### Per-title probes

Before encoding, a video's preparation encodes eight sample windows at two CRFs and scores them
with VMAF, to pick the CRF that meets the template's target. How long that takes, with the node
idle and with it full of chunk encodes:

| Source | Node | Samples at once | Idle | Node full |
|--------|------|-----------------|------|-----------|
| 1080p | Node 3 | 2 | 142 s | 328–365 s |
| 1080p | Node 3 | 8 | 44 s | 120–142 s |
| 1080p | Node 4 | 2 | 51 s | 234–311 s |
| 1080p | Node 4 | 8 | 46 s | 121 s |
| 4K | Node 3 | 2 | 397 s | 624 s |
| 4K | Node 3 | 4 | 207 s | 428 s |

On a loaded node, running more samples at once is what shortens a probe: on Node 4, eight at once
took the probe from about 290 to 121 seconds and cost the chunk encodes no measurable throughput.
Lowering the encodes' priority (`nice 10`) shortened it by 10% at most. NukeVideo runs one sample
per 16 cores, between 2 and 4 (`PROBE_CONCURRENCY`).

### Faster presets

Measured on 7 November 2026 on a desktop Ryzen 7 5700X, in a container capped at four CPUs: the
two 1080p clips encoded at each preset, with each preset's CRF set to reach the same pooled VMAF
as preset 6.

| Preset | Bytes vs preset 6 | Speed vs preset 6 |
|--------|-------------------|-------------------|
| 7 | +7–10% | 1.35–1.42× |
| 8 | +19–22% | 1.97–2.15× |
| 10 and 12 | +44–87% | — |

The worst window scored the same at presets 6, 7 and 8. Two clips is a small sample: weigh the
trade-off on your own content before moving a template off preset 6.

## What production taught us

### Videos in flight

A video holds its slot from the moment it is admitted until it is packaged, and most of that time
it feeds no encoder: it is downloading, probing or packaging. With two videos per node, a
192-thread worker had no chunk to encode a third of the time while thousands of videos waited.
Raising `VIDEOS_PER_NODE` to five, with five preparations per node to match
(`ORCHESTRATION_WORKER_PROCESSES`), took Node 1 from about 3,250 to 5,350 chunk encodes an hour.

### Audio passes

Each audio rendition is one Opus pass of about one core and 50 MB, run on the `sidecar` queue
while the video encodes; a video is packaged once all of them are done. Passes took 107 seconds on
average. With a flat three per node, the default then, a run of films with ten audio renditions each (five
dubbed tracks, stereo plus 5.1) left 16 of the fleet's 21 slots in videos whose video was encoded
and whose audio waited in a queue of over a hundred passes, and nothing new was admitted.
Twelve on each full worker cleared it, at a cost of a few percent of their CPU, and that is now
the default: one pass per 16 cores, never fewer than three. If your sources carry many audio
tracks on a small fleet, raise `SIDECAR_WORKER_PROCESSES`.

### TrueHD on a saturated node

Decoding TrueHD means about 1,200 small frames a second, each handed between threads, and on a
node running twice as many threads as it has, each of those handoffs waits its turn. On a node at
that load TrueHD decoded at 6.5× real time, against 94× idle, and the 5.1 pass of a
2 h 49 min film did not finish within its 30-minute timeout. Lowering the encodes' priority did
not help; in a reproduction at the same load, keeping two cores free of encodes made it eleven
times faster. Long films with TrueHD tracks remain a known failure on a fully loaded fleet.

### Workers away from the chunk store

Nodes 3 and 4 encode chunks over a VPN about 70 ms from the chunk store, as `CHUNKS_ONLY`
workers: a chunk reads one window of the source and writes back a few megabytes, which latency
barely touches. The one exception is a Matroska file without an index (Cues), where reaching any
window means reading the file from its start: its chunks time out on the distant nodes and never
on the ones next to the store. See [Workers away from the store](/guide/nodes#workers-away-from-the-store).
