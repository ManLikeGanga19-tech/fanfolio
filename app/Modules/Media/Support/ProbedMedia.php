<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use App\Modules\Media\Enums\MediaKind;

/** What a file really is, read from its bytes (never from its name). */
final readonly class ProbedMedia
{
    public function __construct(
        public MediaKind $kind,
        public ?int $width = null,
        public ?int $height = null,
        public ?int $durationMs = null,
        public bool $hasAudio = false,
    ) {}

    public function durationSeconds(): ?int
    {
        return $this->durationMs === null ? null : intdiv($this->durationMs + 500, 1000);
    }
}
