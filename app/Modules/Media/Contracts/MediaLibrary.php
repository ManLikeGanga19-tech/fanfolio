<?php

declare(strict_types=1);

namespace App\Modules\Media\Contracts;

use App\Modules\Media\Contracts\Data\LibraryItem;

/**
 * M4 PR 4: a creator's post files, for posts and the library (Content module). Profile
 * photos and covers are not post media and never appear here.
 */
interface MediaLibrary
{
    /**
     * The post files with these ids, keyed by id. Ids that are not post files are missing.
     *
     * @param  list<string>  $mediaIds
     * @return array<string, LibraryItem>
     */
    public function find(array $mediaIds): array;

    /**
     * An owner's post files that are, or may still become, usable, newest first.
     *
     * @return list<LibraryItem>
     */
    public function ownedBy(string $ownerId, int $limit = 200): array;
}
