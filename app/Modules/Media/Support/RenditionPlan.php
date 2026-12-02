<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use App\Modules\Media\Enums\MediaKind;

/**
 * Spec "Transcode": which renditions a file gets. Video: the H.264 ladder from 240p to
 * 1080p by the picture's short side (so a portrait phone video gets the same quality as a
 * landscape one), never above the source; plus AAC audio when it has sound. Photos: a
 * one-frame video in the photo sizes. Audio: AAC only. Anything above the software-DRM cap
 * (480p) is hardware-only.
 */
final class RenditionPlan
{
    /** @return list<Rendition> */
    public static function for(ProbedMedia $media): array
    {
        if ($media->kind === MediaKind::Audio) {
            return [self::audio()];
        }

        $short = min($media->width ?? 0, $media->height ?? 0);

        if ($short < 2) {
            return [];
        }

        $cap = min($short, config()->integer('fanfolio.media.max_height'));
        $software = config()->integer('fanfolio.media.software_drm_max_height');

        if ($media->kind === MediaKind::Image) {
            $kbps = config()->integer('fanfolio.media.photo_kbps');
            $rungs = array_fill_keys(self::ints(config()->array('fanfolio.media.photo_heights')), $kbps);
        } else {
            $rungs = [];

            foreach (config()->array('fanfolio.media.ladder') as $height => $kbps) {
                $rungs[(int) $height] = is_int($kbps) ? $kbps : 0;
            }
        }

        ksort($rungs);
        $fits = array_filter($rungs, static fn (int $height): bool => $height <= $cap, ARRAY_FILTER_USE_KEY);

        // Smaller than the lowest rung: one rendition at the source's own (even) size.
        if ($fits === []) {
            $size = $cap - $cap % 2;
            $fits = [$size => (int) reset($rungs)];
        }

        $renditions = [];

        foreach ($fits as $height => $kbps) {
            $renditions[] = new Rendition(Rendition::VIDEO, $height.'p', $height, $kbps, $height > $software);
        }

        if ($media->kind === MediaKind::Video && $media->hasAudio) {
            $renditions[] = self::audio();
        }

        return $renditions;
    }

    private static function audio(): Rendition
    {
        return new Rendition(Rendition::AUDIO, 'audio', null, config()->integer('fanfolio.media.audio_kbps'), false);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<int>
     */
    private static function ints(array $values): array
    {
        return array_values(array_map(static fn (mixed $value): int => is_int($value) ? $value : 0, $values));
    }
}
