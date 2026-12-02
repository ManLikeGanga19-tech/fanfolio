<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use App\Modules\Media\Contracts\Data\ContentKey;
use Illuminate\Support\Facades\Process;

/**
 * Spec "Package and encrypt" (M4 PR 3): Shaka Packager turns one variant's renditions into
 * CMAF segments with an HLS and a DASH manifest, encrypted with CENC `cbcs` from the
 * first segment (no clear lead). Renditions up to 480p and audio use the SD key; larger
 * ones the HD key, so a software-DRM licence that only carries the SD key cannot open them.
 *
 * Both variants are packaged with the same keys and the same IV, so their segments are
 * interchangeable and one init segment serves either (D-26). Key material is passed to the
 * packager only, and neither the command nor its output is ever logged.
 */
final readonly class Packager
{
    /**
     * @param  list<array{rendition: Rendition, input: string}>  $streams  inputs relative to $workDir
     * @param  array<string, ContentKey>  $keys  by label ("SD", "HD")
     * @param  string  $outDir  relative to $workDir, e.g. "out/a"
     *
     * @throws ProcessingFailed
     */
    public function package(string $workDir, array $streams, array $keys, string $iv, string $outDir): void
    {
        $descriptors = [];

        foreach ($streams as ['rendition' => $rendition, 'input' => $input]) {
            $folder = $rendition->folder();
            $fields = [
                "in={$input}",
                'stream='.$rendition->stream,
                "init_segment={$outDir}/{$folder}/init.mp4",
                "segment_template={$outDir}/{$folder}/\$Number\$.m4s",
                "playlist_name={$folder}/stream.m3u8",
                'drm_label='.$rendition->keyLabel(),
            ];

            if ($rendition->stream === Rendition::AUDIO) {
                $fields[] = 'hls_group_id=audio';
                $fields[] = 'hls_name=Audio';
            }

            $descriptors[] = implode(',', $fields);
        }

        $keySpec = implode(',', array_map(
            static fn (string $label, ContentKey $key): string => "label={$label}:key_id={$key->keyId}:key={$key->keyHex}:iv={$iv}",
            array_keys($keys), $keys,
        ));

        $result = Process::path($workDir)
            ->timeout(config()->integer('fanfolio.media.processing_timeout_seconds'))
            ->run([
                'packager', ...$descriptors,
                '--protection_scheme', 'cbcs',
                '--enable_raw_key_encryption', '--keys', $keySpec,
                '--protection_systems', config()->string('fanfolio.media.protection_systems'),
                '--clear_lead', '0',
                '--segment_duration', (string) config()->integer('fanfolio.media.segment_seconds'),
                '--hls_master_playlist_output', "{$outDir}/master.m3u8",
                '--mpd_output', "{$outDir}/manifest.mpd",
            ]);

        if (! $result->successful() || ! is_file("{$workDir}/{$outDir}/master.m3u8") || ! is_file("{$workDir}/{$outDir}/manifest.mpd")) {
            // Its output can echo the flags, keys included: never pass it on.
            throw new ProcessingFailed('package', (int) $result->exitCode());
        }
    }
}
