<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use App\Modules\Media\Enums\MediaKind;
use Illuminate\Support\Facades\Process;

/**
 * Reads what a file really is, and samples greyscale frames for perceptual hashes, with
 * FFmpeg (locked stack). Runs on the media worker, which has FFmpeg installed; tests fake
 * the processes.
 */
final class MediaProbe
{
    /** Demuxers that hold a single still picture. */
    private const array IMAGE_FORMATS = ['image2', 'png_pipe', 'jpeg_pipe', 'webp_pipe', 'avif', 'heif', 'mjpeg', 'jpegxl_pipe'];

    /** @throws UnreadableMedia */
    public function probe(string $path): ProbedMedia
    {
        $result = Process::timeout(120)->run(['ffprobe', '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', $path]);
        $data = json_decode($result->output(), true);

        if (! $result->successful() || ! is_array($data) || ! is_array($data['format'] ?? null) || ! is_array($data['streams'] ?? null)) {
            throw new UnreadableMedia('ffprobe could not read the file.');
        }

        $format = is_string($data['format']['format_name'] ?? null) ? $data['format']['format_name'] : '';
        $video = $audio = null;

        foreach ($data['streams'] as $stream) {
            if (! is_array($stream)) {
                continue;
            }

            // Cover art inside an audio file is a picture stream; it does not make it a video.
            $coverArt = is_array($stream['disposition'] ?? null) && ($stream['disposition']['attached_pic'] ?? 0) === 1;

            if (($stream['codec_type'] ?? null) === 'video' && $video === null && ! $coverArt) {
                $video = $stream;
            } elseif (($stream['codec_type'] ?? null) === 'audio' && $audio === null) {
                $audio = $stream;
            }
        }

        $isImage = $video !== null && array_intersect(explode(',', $format), self::IMAGE_FORMATS) !== [];
        $kind = match (true) {
            $isImage => MediaKind::Image,
            $video !== null => MediaKind::Video,
            $audio !== null => MediaKind::Audio,
            default => throw new UnreadableMedia('No video or audio stream.'),
        };

        return new ProbedMedia(
            $kind,
            $video !== null && is_numeric($video['width'] ?? null) ? (int) $video['width'] : null,
            $video !== null && is_numeric($video['height'] ?? null) ? (int) $video['height'] : null,
            $isImage ? null : $this->milliseconds($data['format']['duration'] ?? null),
            $audio !== null,
        );
    }

    /**
     * Up to $count 32×32 greyscale frames (1,024 bytes each), spread through a video, or the
     * one frame of a photo. Audio has none.
     *
     * @return list<string>
     */
    public function frames(string $path, ProbedMedia $media, int $count): array
    {
        if ($media->kind === MediaKind::Audio) {
            return [];
        }

        $offsets = [null];

        if ($media->kind === MediaKind::Video && ($media->durationMs ?? 0) > 0) {
            $offsets = [];
            for ($i = 1; $i <= $count; $i++) {
                $offsets[] = intdiv($media->durationMs * $i, $count + 1);
            }
        }

        $frames = [];

        foreach ($offsets as $ms) {
            $seek = $ms === null ? [] : ['-ss', sprintf('%d.%03d', intdiv($ms, 1000), $ms % 1000)];
            $result = Process::timeout(120)->run([
                'ffmpeg', '-v', 'error', ...$seek, '-i', $path, '-frames:v', '1',
                '-vf', 'scale=32:32:flags=area,format=gray', '-f', 'rawvideo', '-',
            ]);

            $size = PerceptualHash::SIDE * PerceptualHash::SIDE;

            if ($result->successful() && strlen($result->output()) >= $size) {
                $frames[] = substr($result->output(), 0, $size);
            }
        }

        return $frames;
    }

    /** "12.345" seconds as 12345 ms, without floats. */
    private function milliseconds(mixed $seconds): ?int
    {
        if (! is_string($seconds) || preg_match('/^(\d+)(?:\.(\d+))?$/', $seconds, $m) !== 1) {
            return null;
        }

        return (int) $m[1] * 1000 + (int) str_pad(substr($m[2] ?? '', 0, 3), 3, '0');
    }
}
