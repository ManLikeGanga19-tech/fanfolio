<?php

declare(strict_types=1);

namespace App\Modules\Media\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** Spec event: the file's renditions are transcoded, encrypted and stored (M4 PR 3). */
final readonly class MediaTranscoded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /** @param  list<string>  $profiles  e.g. ["240p", "360p", "480p", "audio"] */
    public function __construct(
        public string $mediaId,
        public string $ownerId,
        public string $kind,
        public array $profiles,
    ) {}
}
