<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * The seek index (Cues) of a Matroska source. Every chunk opens the mirrored source at its own
 * window with `-ss`; without Cues ffmpeg cannot jump there and reads the file from its first byte
 * instead, so a chunk near the end pulls the whole source over the link to the chunk store. On
 * the LAN that costs seconds; on a node behind a tunnel, chunk after chunk ran out its 480s
 * (videos 23571, 24193 and 27684, which no retry could save). Files cut by streaming tools and
 * browser recordings (MediaRecorder WebM) come without one.
 */
class SeekIndex
{
    private const EXTENSIONS = ['mkv', 'webm'];

    /**
     * Share of the file a seek past its end may read and still count as indexed. With Cues it
     * reads from the last cue point on (a few percent); without, the whole file (above 100%,
     * re-reads included). Nothing in between, so the line can sit anywhere in the gap.
     */
    private const MISSING_RATIO = 0.5;

    public static function applies(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
    }

    /**
     * Whether seeking in the file reads it linearly. Measured, not looked up: a Cues element that
     * exists but stops short (a muxer killed mid-write) is as useless as none, and what the chunks
     * pay for is the read. A local seek past the end is either a jump to the last cue point or a
     * scan of the whole file, so a file that has its index answers in milliseconds.
     *
     * False whenever the answer is unclear (no video, unreadable file, a probe that timed out):
     * rebuilding is only worth doing on evidence.
     */
    public static function missing(string $path): bool
    {
        $size = @filesize($path);

        if (! $size) {
            return false;
        }

        try {
            $process = Process::timeout(300)->run([
                'ffmpeg', '-nostdin', '-hide_banner', '-v', 'debug',
                '-ss', '1000000000', '-i', $path,
                '-map', '0:v?', '-c', 'copy', '-f', 'null', '-',
            ]);
        } catch (Throwable) {
            // A timed-out probe proves nothing, and must not cost the preparation its attempt.
            return false;
        }

        // The input's AVIOContext reports what it read as it closes, at debug level.
        if (! preg_match_all('/Statistics: (\d+) bytes read/', $process->errorOutput(), $matches)) {
            return false;
        }

        return max(array_map('intval', $matches[1])) > $size * self::MISSING_RATIO;
    }

    /**
     * Rewrite the file in place with mkvmerge, which writes Cues by default and keeps everything
     * the stream probe reads off it (BCP-47 languages, track flags, attachments) in the same
     * order, so stream indexes recorded against the old file still point at the same tracks.
     * Only replaces the file when the copy holds the same streams; otherwise the original stays
     * and the caller carries on with it, slow but whole.
     *
     * @param  callable(): void  $tick  called every second while mkvmerge runs
     */
    public static function rebuild(string $path, int $timeout, callable $tick): bool
    {
        // Same extension: mkvmerge picks WebM mode from it.
        $rebuilt = preg_replace('/(\.[^.\/]+)$/', '.reindex$1', $path);

        try {
            $process = Process::timeout($timeout)->start(['mkvmerge', '-q', '-o', $rebuilt, $path]);

            // Polled: mkvmerge -q is silent, and a long rewrite without heartbeats gets reaped.
            // running() never looks at the timeout (only wait() does), so the loop enforces it:
            // past it mkvmerge is killed and this throws.
            while ($process->running()) {
                $process->ensureNotTimedOut();
                $tick();
                usleep(1_000_000);
            }

            // 1 is warnings only: the file is written and valid.
            if (! in_array($process->wait()->exitCode(), [0, 1], true)
                || self::signature($rebuilt) !== self::signature($path)) {
                return false;
            }

            return rename($rebuilt, $path);
        } catch (Throwable) {
            return false;
        } finally {
            @unlink($rebuilt);
        }
    }

    /** The streams as ffprobe indexes them: what every recorded `meta.index` points into. */
    private static function signature(string $path): ?string
    {
        $process = Process::timeout(60)->run([
            'ffprobe', '-v', 'error', '-show_entries', 'stream=index,codec_type,codec_name', '-of', 'csv=p=0', $path,
        ]);

        return $process->successful() ? trim($process->output()) : null;
    }
}
