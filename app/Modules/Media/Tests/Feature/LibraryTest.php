<?php

declare(strict_types=1);

use App\Modules\Media\Contracts\Data\LibraryItem;
use App\Modules\Media\Contracts\MediaLibrary;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Enums\MediaPurpose;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Models\MediaAsset;
use Illuminate\Support\Str;

// M4 PR 4a: the MediaLibrary contract the Content module reads post files through.

function libraryFile(string $ownerId, MediaStatus $status, MediaPurpose $purpose = MediaPurpose::Post, ?string $created = null): MediaAsset
{
    $asset = new MediaAsset;
    $id = strtolower((string) Str::ulid());
    $asset->forceFill([
        'id' => $id, 'owner_id' => $ownerId, 'kind' => MediaKind::Video, 'purpose' => $purpose, 'status' => $status,
        'filename' => "{$status->value}.mp4", 'mime' => 'video/mp4', 'size_bytes' => 2048, 'part_bytes' => 1024, 'part_count' => 2,
        'original_key' => MediaAsset::originalKeyFor($id), 'duration_s' => 42, 'processing_stage' => $status === MediaStatus::Processing ? 'encrypting' : null,
        'processing_percent' => null, 'created_at' => $created ?? now(),
    ])->save();

    return $asset;
}

it('finds post files by id, with their status, and never profile photos', function (): void {
    $owner = '01jowner000000000000000001';
    $ready = libraryFile($owner, MediaStatus::Ready);
    $processing = libraryFile($owner, MediaStatus::Processing);
    $avatar = libraryFile($owner, MediaStatus::Ready, MediaPurpose::Avatar);

    $found = app(MediaLibrary::class)->find([$ready->id, $processing->id, $avatar->id, '01jmissing0000000000000001']);

    expect(array_keys($found))->toEqualCanonicalizing([$ready->id, $processing->id])
        ->and($found[$ready->id]->ready())->toBeTrue()
        ->and($found[$ready->id]->usable())->toBeTrue()
        ->and($found[$ready->id]->durationSeconds)->toBe(42)
        ->and($found[$processing->id]->ready())->toBeFalse()
        ->and($found[$processing->id]->usable())->toBeTrue()
        ->and($found[$processing->id]->processingStage)->toBe('encrypting')
        ->and(app(MediaLibrary::class)->find([]))->toBe([]);
});

it("lists an owner's usable post files, newest first", function (): void {
    $owner = '01jowner000000000000000001';
    $old = libraryFile($owner, MediaStatus::Ready, created: now()->subDay()->toDateTimeString());
    $new = libraryFile($owner, MediaStatus::Review);
    libraryFile($owner, MediaStatus::Failed);
    libraryFile($owner, MediaStatus::Quarantined);
    libraryFile($owner, MediaStatus::Ready, MediaPurpose::Cover);
    libraryFile('01jsomeoneelse000000000001', MediaStatus::Ready);

    $items = app(MediaLibrary::class)->ownedBy($owner);

    expect(array_map(fn (LibraryItem $item): string => $item->id, $items))->toBe([$new->id, $old->id])
        ->and($items[0]->status)->toBe('review')
        ->and($items[0]->ready())->toBeFalse();
});
