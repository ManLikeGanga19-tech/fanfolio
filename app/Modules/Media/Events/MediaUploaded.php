<?php

declare(strict_types=1);

namespace App\Modules\Media\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Every part of an upload arrived and was joined in the private ingest bucket (spec
 * "Upload to publish", step 2). The safety scan starts from this (M4 PR 2). Nothing about
 * the file is visible to anyone yet.
 */
final readonly class MediaUploaded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $mediaId,
        public string $ownerId,
        public string $kind,
        public string $purpose,
    ) {}
}
