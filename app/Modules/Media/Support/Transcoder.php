<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use Closure;
use Illuminate\Support\Facades\Process;

/**
 * Spec "Transcode" (M4 PR 3), with FFmpeg on the media worker: the renditions of the
 * ladder, the poster and the heavily blurred preview. Every output has its metadata
 * stripped (no location or camera data leaks), and every video rendition has a keyframe at
 * the same fixed times, so segments line up across the ladder and across the A/B variants
 * (D-26). Tests fake the processes; TranscodeToolsTest runs the real ones.
 */
final readonly class Transcoder
{
    /**
     * The video ladder in one FFmpeg run per variant: the source is decoded once, marked
     * (when a forensic filter is given), split and scaled to each size.
     *
     * @param  list<Rendition>  $renditions  video renditions only
     * @param  Closure(int): void  $progress  microseconds of the source done so far
     *
     * @throws ProcessingFailed
     */
    public function video(string $source, array $renditions, ?string $markFilter, string $outDir, Closure $progress): void
    {
        $count = count($renditions);
        $graph = '[0:v]'.($markFilter === null ? '' : $markFilter.',').'split='.$count.implode('', array_map(static fn (int $i): string => "[s{$i}]", range(0, $count - 1)));
        $outputs = [];

        foreach ($renditions as $i => $rendition) {
            $graph .= ";[s{$i}]".$this->scale((int) $rendition->size).",setsar=1[o{$i}]";
            $outputs = [...$outputs, '-map', "[o{$i}]", ...$this->h264($rendition->kbps), "{$outDir}/{$rendition->profile}.mp4"];
        }

        $this->run('video', [...$this->ffmpeg(), '-progress', 'pipe:1', '-nostats', '-i', $source, '-filter_complex', $graph, ...$outputs], $progress);
    }

    /**
     * A photo as a one-frame video (spec: so photos get DRM too), one per size.
     *
     * @param  list<Rendition>  $renditions
     *
     * @throws ProcessingFailed
     */
    public function photo(string $source, array $renditions, string $outDir): void
    {
        foreach ($renditions as $rendition) {
            $this->run('photo', [...$this->ffmpeg(), '-i', $source,
                '-vf', $this->scale((int) $rendition->size).',setsar=1', '-frames:v', '1', '-r', '1',
                ...$this->h264($rendition->kbps), '-tune', 'stillimage', "{$outDir}/{$rendition->profile}.mp4"]);
        }
    }

    /** @throws ProcessingFailed */
    public function audio(string $source, Rendition $rendition, string $out): void
    {
        $this->run('audio', [...$this->ffmpeg(), '-i', $source, '-map', '0:a:0', '-vn', '-sn', '-dn',
            '-c:a', 'aac', '-b:a', $rendition->kbps.'k', '-ac', '2', '-ar', '48000',
            '-map_metadata', '-1', '-map_chapters', '-1', $out]);
    }

    /**
     * The poster (at most 1280 px) and, from it, the heavily blurred preview a locked post
     * shows. From a video, a frame a tenth of the way in (at most 1 s), past any black
     * opening frame.
     *
     * @throws ProcessingFailed
     */
    public function stills(string $source, ?int $durationMs, string $poster, string $preview): void
    {
        $ms = $durationMs === null ? null : min(1000, intdiv($durationMs, 10));
        $at = $ms === null ? [] : ['-ss', sprintf('%d.%03d', intdiv($ms, 1000), $ms % 1000)];

        $this->run('poster', [...$this->ffmpeg(), ...$at, '-i', $source, '-frames:v', '1',
            '-vf', 'scale=w=1280:h=1280:force_original_aspect_ratio=decrease', '-map_metadata', '-1', '-q:v', '4', $poster]);
        $this->run('preview', [...$this->ffmpeg(), '-i', $poster,
            '-vf', 'scale=96:-2,gblur=sigma=6,scale=640:-2', '-map_metadata', '-1', '-q:v', '6', $preview]);

        foreach ([$poster, $preview] as $file) {
            if (! is_file($file) || filesize($file) === 0) {
                throw new ProcessingFailed('stills', 0, 'No image was written.');
            }
        }
    }

    /** Scales the short side to $size, whichever way round the picture is. */
    private function scale(int $size): string
    {
        return "scale=w='if(gt(iw,ih),-2,{$size})':h='if(gt(iw,ih),{$size},-2)'";
    }

    /** @return list<string> */
    private function ffmpeg(): array
    {
        return ['ffmpeg', '-nostdin', '-v', 'error', '-y'];
    }

    /** @return list<string> H.264 at a capped bitrate, keyframes at fixed times, no other streams or metadata. */
    private function h264(int $kbps): array
    {
        $keyframe = config()->integer('fanfolio.media.keyframe_seconds');

        return ['-c:v', 'libx264', '-preset', config()->string('fanfolio.media.x264_preset'), '-profile:v', 'high', '-pix_fmt', 'yuv420p',
            '-b:v', $kbps.'k', '-maxrate', intdiv($kbps * 11, 10).'k', '-bufsize', ($kbps * 2).'k',
            '-force_key_frames', "expr:gte(t,n_forced*{$keyframe})", '-sc_threshold', '0',
            '-an', '-sn', '-dn', '-map_metadata', '-1', '-map_chapters', '-1'];
    }

    /**
     * @param  list<string>  $command
     * @param  (Closure(int): void)|null  $progress
     *
     * @throws ProcessingFailed
     */
    private function run(string $step, array $command, ?Closure $progress = null): void
    {
        $timeout = config()->integer('fanfolio.media.processing_timeout_seconds');
        $result = Process::timeout($timeout)->run($command, $progress instanceof Closure ? static function (string $type, string $output) use ($progress): void {
            if ($type === 'out' && preg_match_all('/^out_time_us=(\d+)$/m', $output, $m) > 0) {
                $progress((int) end($m[1]));
            }
        } : null);

        if (! $result->successful()) {
            throw new ProcessingFailed($step, (int) $result->exitCode(), mb_substr(trim($result->errorOutput()), -500));
        }
    }
}
