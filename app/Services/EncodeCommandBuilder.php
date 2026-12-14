<?php

namespace App\Services;

use App\Models\Stream;
use App\Support\MediaSource;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class EncodeCommandBuilder
{
    /**
     * Assemble a multi-output ffmpeg command reading one `$source`, one output per stream.
     * `$gapFill` is {@see ChunkTranscodeService::buildVideoArguments()}'s.
     * Pass `$start`/`$end` for a video chunk: `-ss/-to` before `-i` plus re-encode cuts exactly
     * `[start, end)` frame-accurately (a `-c copy` extract can't — it snaps back to the previous
     * keyframe and the windows overlap). Omit them for audio/subtitle sidecars (whole source).
     *
     * `$fitDuration` fits every audio output to exactly that many seconds — silence padded onto a
     * short source, a long one cut — for a track added to a video whose timeline is already fixed
     * ({@see AddTrackService}).
     *
     * `$keepTimestamps` is for a `$source` that is {@see tracks()}'s copy: see there.
     *
     * `$seekPreroll` (seconds) seeks that far before `$start` on the input and trims the pre-roll
     * accurately on the output (`-ss <preroll> -t <duration>`). Used as a fallback when a fast
     * input `-ss` overshoots a Matroska keyframe boundary and skips the chunk's opening GOP.
     *
     * @param  Collection<int,Stream>  $streams
     * @param  array<int,string>  $outputPaths  stream id → local output path
     */
    public static function build(Collection $streams, string $source, array $outputPaths, ?float $start = null, ?float $end = null, ?array $gapFill = null, ?float $fitDuration = null, bool $keepTimestamps = false, float $seekPreroll = 0.0): string
    {
        $types = $streams->pluck('type')->unique();

        // A subtitle output ends the whole ffmpeg session with exit 0 once its sparse text stream
        // runs dry, cutting every sibling output short without a word on stderr. Own pass, always.
        if ($types->count() > 1 && $types->contains('subtitle')) {
            throw new InvalidArgumentException('Subtitle outputs need an ffmpeg pass of their own');
        }

        $windowed = $start !== null && $end !== null;
        $preroll = ($windowed && $seekPreroll > 0.0 && $start > 0.0) ? min($start, $seekPreroll) : 0.0;

        // Microseconds, not tenths of a millisecond: window bounds are keyframe timestamps, and at
        // four decimals an MP4 source's 1/24000-style timebase rounds to the wrong side of a frame
        // often enough to matter — neighbouring chunks then both hold it, or neither does, and
        // every such join moves the picture a frame against the single-pass audio.
        if ($windowed && $preroll > 0.0) {
            $seek = sprintf('-ss %.6f ', $start - $preroll);
            $outputTrim = sprintf('-ss %.6f -t %.6f ', $preroll, max(0.0, $end - $start));
        } elseif ($windowed) {
            $seek = sprintf('-ss %.6f -to %.6f ', $start, $end);
            $outputTrim = '';
        } else {
            $seek = '';
            $outputTrim = '';
        }

        // Decode-side flags (hwaccel / thread cap) only apply to single-rendition video jobs;
        // sidecar passes mix audio+subtitle streams and always decode in software.
        $input = $streams->count() === 1 && $streams->first()->type === 'video'
            ? (new ChunkTranscodeService($streams->first()))->inputArguments($windowed)
            : '';

        $reconnect = MediaSource::reconnectArguments($source);
        $reconnect = $reconnect === [] ? '' : implode(' ', $reconnect).' ';

        $copyts = $keepTimestamps ? '-copyts ' : '';

        $parts = [sprintf('ffmpeg -hide_banner -y %s-i "%s"', $copyts.$reconnect.$input.$seek, $source)];

        foreach ($streams as $stream) {
            $svc = new ChunkTranscodeService($stream);
            $path = $outputPaths[$stream->id];

            $parts[] = match ($stream->type) {
                'video' => sprintf('%s-fps_mode passthrough %s -f %s "%s"', $outputTrim, $svc->buildVideoArguments($windowed, $gapFill, trimmed: $preroll > 0.0), $svc->outputFormat(), $path),
                'audio' => sprintf('%s%s -movflags +faststart -f %s "%s"', $svc->buildAudioArguments(), self::fit($fitDuration), $svc->outputFormat(), $path),
                'subtitle' => sprintf('-map %s -c:s webvtt -f %s "%s"', $svc->mapTarget(), $svc->outputFormat(), $path),
            };
        }

        return implode(' ', $parts);
    }

    /**
     * The same command with ffmpeg printing errors alone, for a caller that reads its output only to
     * say why it failed. At the default level that output opens with the source's banner, and a
     * message cut to a few hundred characters showed the metadata and lost the line that mattered
     * (an NVIDIA driver too old for the build's NVENC, in the case that found this).
     */
    public static function errorsOnly(string $command): string
    {
        return preg_replace('/^ffmpeg /', 'ffmpeg -v error ', $command, 1);
    }

    /**
     * Copies the source's audio and subtitle tracks into Matroska files, untouched, all in one
     * read of `$source`: each destination gets its `-map` targets in the order given, target
     * `$targets[$n]` being stream `0:$n` of that copy.
     *
     * Read once from local disk at preparation, it spares every sidecar pass the whole source: a
     * film's tracks are interleaved with its picture, so a pass after one audio track reads every
     * byte of the file, and a film with six audio tracks read its 36 GB remux six times over.
     *
     * The copy keeps each track's offset from the source's start, but a plain read of it would
     * re-zero them against its own first packet — audio that opens half a second in would then
     * play half a second early. So it is read with `-copyts` ({@see build()}'s `$keepTimestamps`),
     * which lands every track exactly where a read of the source puts it.
     *
     * @param  array<string,list<string>>  $copies  destination → `-map` targets, e.g. `0:2`
     * @return list<string>
     */
    public static function tracks(string $source, array $copies): array
    {
        $command = ['ffmpeg', '-hide_banner', '-v', 'error', '-y', '-i', $source];

        foreach ($copies as $destination => $targets) {
            foreach ($targets as $target) {
                array_push($command, '-map', $target);
            }

            array_push($command, '-c', 'copy', '-f', 'matroska', $destination);
        }

        return $command;
    }

    /** `-af apad … -t …` for {@see build}'s `$fitDuration`; nothing without one. */
    private static function fit(?float $duration): string
    {
        if ($duration === null) {
            return '';
        }

        $length = sprintf('%.3f', $duration);

        return " -af apad=whole_dur={$length} -t {$length}";
    }
}
