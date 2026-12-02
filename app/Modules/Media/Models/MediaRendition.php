<?php

declare(strict_types=1);

namespace App\Modules\Media\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One encrypted stream of a file (spec data model `media_renditions`): its playlist in the
 * private media bucket, the key id it is encrypted with, and whether only hardware-backed
 * DRM may play it.
 *
 * @property string $id
 * @property string $media_id
 * @property string $stream
 * @property string $profile
 * @property string|null $variant
 * @property string $manifest_key
 * @property string $drm_key_id
 * @property int|null $width
 * @property int|null $height
 * @property int $bitrate_kbps
 * @property bool $hardware_only
 * @property CarbonImmutable $created_at
 */
final class MediaRendition extends Model
{
    use HasUlids;

    public const null UPDATED_AT = null;

    protected $table = 'media_renditions';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'bitrate_kbps' => 'integer',
            'hardware_only' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }
}
