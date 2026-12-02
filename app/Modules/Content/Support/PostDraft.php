<?php

declare(strict_types=1);

namespace App\Modules\Content\Support;

use App\Modules\Content\Enums\PostVisibility;

/** What a creator fills in on StudioUpload: the post's files and details. */
final readonly class PostDraft
{
    /** @param  list<string>  $mediaIds  in the order they appear */
    public function __construct(
        public array $mediaIds,
        public ?string $caption,
        public PostVisibility $visibility,
        public ?int $ppvPriceCredits,
        public bool $isAdult,
    ) {}

    /**
     * D-32: what a confirmation (and in M7, each participant's consent) is given for. Any
     * change to the files, caption, visibility, price or adult flag is a new version.
     */
    public function versionHash(): string
    {
        return hash('sha256', json_encode([
            'v' => 1,
            'media' => $this->mediaIds,
            'caption' => $this->caption ?? '',
            'visibility' => $this->visibility->value,
            'ppv_price_credits' => $this->ppvPriceCredits,
            'is_adult' => $this->isAdult,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
