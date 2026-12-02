<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

/** One stream of the ladder a file is transcoded to (M4 PR 3). */
final readonly class Rendition
{
    public const string VIDEO = 'video';

    public const string AUDIO = 'audio';

    /**
     * @param  string  $stream  "video" or "audio"
     * @param  string  $profile  "240p"…"1080p" by the picture's short side, or "audio"
     * @param  int|null  $size  the short side in pixels (null for audio)
     * @param  bool  $hardwareOnly  above the software-DRM cap: encrypted with the HD key
     */
    public function __construct(
        public string $stream,
        public string $profile,
        public ?int $size,
        public int $kbps,
        public bool $hardwareOnly,
    ) {}

    /** The DRM key label: software DRM is only ever given the SD key (spec "Fallback"). */
    public function keyLabel(): string
    {
        return $this->hardwareOnly ? 'HD' : 'SD';
    }

    /** Where Shaka Packager writes the stream, inside one variant's folder. */
    public function folder(): string
    {
        return $this->stream === self::AUDIO ? 'audio' : 'video/'.$this->profile;
    }
}
