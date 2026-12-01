<?php

declare(strict_types=1);

namespace App\Modules\Media\Contracts;

use App\Modules\Media\Contracts\Data\MediaStill;
use App\Modules\Media\Contracts\Data\ReviewDetails;

/**
 * M4 PR 2c: files the scan sent to review, for the moderation queue (canvas
 * AdminModeration: blurred preview, "Reveal (logged)", Approve, Remove). Trust & Safety
 * checks staff abilities and writes the case decision; this only acts on the file.
 * Quarantined files never come through here: they are never shown to anyone.
 */
interface MediaReview
{
    /** Null unless the file is waiting for review. */
    public function details(string $mediaId): ?ReviewDetails;

    /**
     * The blurred still (`blurred`), or a clear one (`frame-0` to `frame-3`), only while
     * the file waits for review. The caller logs every reveal and serves it uncached.
     */
    public function still(string $mediaId, string $still): ?MediaStill;

    /** Not a problem after all: the file goes on to processing. */
    public function approve(string $mediaId, string $staffId): void;

    /** Not allowed on FanFolio: the file is rejected and deleted. */
    public function remove(string $mediaId, string $staffId): void;
}
