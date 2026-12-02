<?php

declare(strict_types=1);

namespace App\Modules\Media\Models;

use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Enums\MediaPurpose;
use App\Modules\Media\Enums\MediaStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One uploaded file and where it is in the pipeline (spec "Media and DRM pipeline").
 * The original sits in the private ingest bucket under the asset's id; the file name the
 * creator chose is kept for their own library only, never in a storage key.
 *
 * @property string $id
 * @property string $owner_id
 * @property MediaKind $kind
 * @property MediaPurpose $purpose
 * @property MediaStatus $status
 * @property string $filename
 * @property string $mime
 * @property int $size_bytes
 * @property int $part_bytes
 * @property int $part_count
 * @property string $original_key
 * @property string|null $multipart_upload_id
 * @property int|null $duration_s
 * @property int|null $width
 * @property int|null $height
 * @property string|null $sha256
 * @property string|null $phash
 * @property array<string, mixed>|null $scan
 * @property string|null $failure
 * @property string|null $processing_stage "transcoding" or "encrypting" (M4 PR 3)
 * @property int|null $processing_percent
 * @property string|null $poster_key in the private media bucket
 * @property string|null $preview_key the heavily blurred still a locked post shows
 * @property CarbonImmutable|null $uploaded_at
 * @property CarbonImmutable|null $scanned_at
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class MediaAsset extends Model
{
    use HasUlids;

    protected $table = 'media_assets';

    protected $guarded = ['*'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'uploading', 'purpose' => 'post'];

    /** The object key of the original in the ingest bucket. */
    public static function originalKeyFor(string $id): string
    {
        return $id.'/original';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => MediaKind::class,
            'purpose' => MediaPurpose::class,
            'status' => MediaStatus::class,
            'size_bytes' => 'integer',
            'part_bytes' => 'integer',
            'part_count' => 'integer',
            'duration_s' => 'integer',
            'processing_percent' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'scan' => 'array',
            'uploaded_at' => 'immutable_datetime',
            'scanned_at' => 'immutable_datetime',
            'ready_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
