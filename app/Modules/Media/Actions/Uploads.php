<?php

declare(strict_types=1);

namespace App\Modules\Media\Actions;

use App\Modules\Creators\Contracts\CreatorEligibility;
use App\Modules\Identity\Contracts\Accounts;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Enums\MediaPurpose;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Events\MediaUploaded;
use App\Modules\Media\Exceptions\UploadRefused;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Storage\ObjectStorage;
use App\Modules\Media\Storage\StorageFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Spec "Direct upload" (M4 PR 1): the browser sends a file in parts straight to the
 * private ingest bucket. The app only starts the upload, signs each part's URL when the
 * browser is ready for it (D-29), and joins the parts at the end. Only creators who may
 * publish, with MFA, can upload; every step checks again.
 */
final readonly class Uploads
{
    public function __construct(
        private ObjectStorage $storage,
        private CreatorEligibility $eligibility,
        private Accounts $accounts,
    ) {}

    public function start(string $ownerId, string $filename, int $size, MediaPurpose $purpose = MediaPurpose::Post): MediaAsset
    {
        $this->ensureAllowed($ownerId, $purpose);

        $filename = $this->cleanFilename($filename);
        $type = MediaKind::forFilename($filename) ?? throw UploadRefused::unsupportedType();
        [$kind, $mime] = $type;

        // D-08: a profile photo or cover is a photo.
        if ($purpose !== MediaPurpose::Post && $kind !== MediaKind::Image) {
            throw UploadRefused::invalid('Choose a photo: JPG, PNG, WebP, HEIC or AVIF.');
        }

        if ($size < 1) {
            throw UploadRefused::invalid('This file is empty.');
        }

        if ($size > $kind->maxBytes()) {
            throw UploadRefused::tooLarge($kind);
        }

        $limit = config()->integer('fanfolio.media.limits.files_per_post');

        if (MediaAsset::query()->where('owner_id', $ownerId)->where('status', MediaStatus::Uploading)->count() >= $limit) {
            throw UploadRefused::tooManyAtOnce($limit);
        }

        $partBytes = config()->integer('fanfolio.media.upload_part_bytes');
        $id = strtolower((string) Str::ulid());
        $key = MediaAsset::originalKeyFor($id);
        $uploadId = $this->storage->start($this->ingest(), $key, $mime);

        $asset = new MediaAsset;
        $asset->forceFill([
            'id' => $id,
            'owner_id' => $ownerId,
            'kind' => $kind,
            'purpose' => $purpose,
            'status' => MediaStatus::Uploading,
            'filename' => $filename,
            'mime' => $mime,
            'size_bytes' => $size,
            'part_bytes' => $partBytes,
            'part_count' => intdiv($size + $partBytes - 1, $partBytes),
            'original_key' => $key,
            'multipart_upload_id' => $uploadId,
        ])->save();

        return $asset;
    }

    /**
     * Signed URLs for the parts the browser is about to send.
     *
     * @param  list<int>  $parts
     * @return array<int, string> part number => URL
     */
    public function signParts(string $ownerId, string $mediaId, array $parts): array
    {
        $this->ensureAllowedFor($ownerId, $mediaId);
        $asset = $this->openUpload($ownerId, $mediaId);

        $max = config()->integer('fanfolio.media.upload_parts_per_request');

        if ($parts === [] || count($parts) > $max || count(array_unique($parts)) !== count($parts)) {
            throw UploadRefused::invalid("Ask for 1 to {$max} different parts at a time.");
        }

        foreach ($parts as $part) {
            if ($part < 1 || $part > $asset->part_count) {
                throw UploadRefused::invalid('That part is not in this upload.');
            }
        }

        // Shows the upload is still alive (an upload nobody touches is cleaned up).
        $asset->touch();

        $ttl = config()->integer('fanfolio.media.upload_url_ttl_minutes') * 60;
        $urls = [];

        foreach ($parts as $part) {
            $urls[$part] = $this->storage->signPart($this->ingest(), $asset->original_key, (string) $asset->multipart_upload_id, $part, $ttl);
        }

        return $urls;
    }

    /**
     * Joins the parts. Every part must be listed exactly once, and the joined file must
     * be the size the creator declared, or the upload fails and its data is deleted.
     *
     * @param  list<array{part: int, etag: string}>  $parts
     */
    public function complete(string $ownerId, string $mediaId, array $parts): MediaAsset
    {
        $this->ensureAllowedFor($ownerId, $mediaId);
        $asset = $this->openUpload($ownerId, $mediaId);

        usort($parts, static fn (array $a, array $b): int => $a['part'] <=> $b['part']);

        if (array_column($parts, 'part') !== range(1, $asset->part_count)) {
            throw UploadRefused::invalid('Send every part of the upload once.');
        }

        try {
            $this->storage->complete($this->ingest(), $asset->original_key, (string) $asset->multipart_upload_id, $parts);
        } catch (StorageFailed) {
            $this->storage->abort($this->ingest(), $asset->original_key, (string) $asset->multipart_upload_id);
            $this->fail($asset, 'parts_rejected');

            throw UploadRefused::incomplete();
        }

        if ($this->storage->size($this->ingest(), $asset->original_key) !== $asset->size_bytes) {
            $this->storage->delete($this->ingest(), $asset->original_key);
            $this->fail($asset, 'size_mismatch');

            throw UploadRefused::incomplete();
        }

        DB::transaction(function () use ($asset): void {
            $asset->forceFill([
                'status' => MediaStatus::Uploaded,
                'multipart_upload_id' => null,
                'uploaded_at' => now(),
            ])->save();

            MediaUploaded::dispatch($asset->id, $asset->owner_id, $asset->kind->value, $asset->purpose->value);
        });

        return $asset;
    }

    /**
     * The creator stops an upload, or clears a card that went nowhere: a failed upload, a
     * file the scan rejected (its data is already deleted), or a copy of a file already in
     * their library. Quarantined files and files in review stay; they belong to the case.
     */
    public function cancel(string $ownerId, string $mediaId): void
    {
        $asset = $this->owned($ownerId, $mediaId);

        if ($asset->status === MediaStatus::Uploading) {
            $this->storage->abort($this->ingest(), $asset->original_key, (string) $asset->multipart_upload_id);
        } elseif (! in_array($asset->status, [MediaStatus::Failed, MediaStatus::Rejected], true) && ($asset->status !== MediaStatus::Removed || $asset->failure !== 'duplicate')) {
            throw UploadRefused::notUploading();
        }

        $asset->forceFill(['status' => MediaStatus::Cancelled, 'multipart_upload_id' => null])->save();
    }

    /** Uploads nobody has touched for `stale_upload_hours`: parts deleted, marked failed. */
    public function abortStale(): int
    {
        $cutoff = now()->subHours(config()->integer('fanfolio.media.stale_upload_hours'));
        $count = 0;

        MediaAsset::query()
            ->where('status', MediaStatus::Uploading)
            ->where('updated_at', '<', $cutoff)
            ->orderBy('id')
            ->each(function (MediaAsset $asset) use (&$count): void {
                $this->storage->abort($this->ingest(), $asset->original_key, (string) $asset->multipart_upload_id);
                $this->fail($asset, 'abandoned');
                $count++;
            });

        return $count;
    }

    /**
     * Post media: only creators who may publish, with MFA. A profile photo or cover
     * (D-08): any signed-in account, so a creator can add one while their application is
     * still being set up; it is scanned like everything else before anyone sees it.
     */
    private function ensureAllowed(string $ownerId, MediaPurpose $purpose): void
    {
        if ($purpose !== MediaPurpose::Post) {
            return;
        }

        if (! $this->accounts->hasMfa($ownerId) || ! $this->eligibility->canPublish($ownerId)) {
            throw UploadRefused::notAllowed();
        }
    }

    /** The rule for an upload already started (unknown uploads are treated as post media). */
    private function ensureAllowedFor(string $ownerId, string $mediaId): void
    {
        $purpose = MediaAsset::query()->whereKey(strtolower($mediaId))->where('owner_id', $ownerId)->value('purpose');

        $this->ensureAllowed($ownerId, $purpose instanceof MediaPurpose ? $purpose : MediaPurpose::Post);
    }

    /** Another creator's upload is "not found", never "forbidden" (SEC-06). */
    private function owned(string $ownerId, string $mediaId): MediaAsset
    {
        $asset = MediaAsset::query()->whereKey(strtolower($mediaId))->where('owner_id', $ownerId)->first();

        return $asset ?? throw UploadRefused::notFound();
    }

    private function openUpload(string $ownerId, string $mediaId): MediaAsset
    {
        $asset = $this->owned($ownerId, $mediaId);

        if ($asset->status !== MediaStatus::Uploading) {
            throw UploadRefused::notUploading();
        }

        return $asset;
    }

    private function fail(MediaAsset $asset, string $reason): void
    {
        $asset->forceFill(['status' => MediaStatus::Failed, 'failure' => $reason, 'multipart_upload_id' => null])->save();
    }

    private function ingest(): string
    {
        return config()->string('fanfolio.media.storage.buckets.ingest');
    }

    /** The name only, no folders or control characters, at most 255 characters. */
    private function cleanFilename(string $filename): string
    {
        $name = basename(str_replace('\\', '/', $filename));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $name));

        return mb_substr($name, -255);
    }
}
