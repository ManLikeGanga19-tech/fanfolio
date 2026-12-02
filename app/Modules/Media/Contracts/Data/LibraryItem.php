<?php

declare(strict_types=1);

namespace App\Modules\Media\Contracts\Data;

use Carbon\CarbonImmutable;

/** One of a creator's post files, as the Content module sees it (M4 PR 4). */
final readonly class LibraryItem
{
    /**
     * @param  string  $kind  video, image or audio
     * @param  string  $status  the pipeline status (uploading … ready, or why it stopped)
     * @param  string|null  $processingStage  transcoding or encrypting, while processing
     */
    public function __construct(
        public string $id,
        public string $ownerId,
        public string $kind,
        public string $status,
        public string $filename,
        public int $sizeBytes,
        public ?int $durationSeconds,
        public ?string $processingStage,
        public ?int $processingPercent,
        public CarbonImmutable $createdAt,
    ) {}

    /** Scanned, transcoded and encrypted: the only state a post can publish with. */
    public function ready(): bool
    {
        return $this->status === 'ready';
    }

    /** Still on its way to ready (or waiting for a moderator): it may go in a post. */
    public function usable(): bool
    {
        return in_array($this->status, ['uploaded', 'scanning', 'processing', 'review', 'ready'], true);
    }
}
