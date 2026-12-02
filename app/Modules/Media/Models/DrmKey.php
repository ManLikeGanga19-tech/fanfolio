<?php

declare(strict_types=1);

namespace App\Modules\Media\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A content key's id (spec data model `drm_keys`). Only the id: key material stays with
 * the DRM provider (or, in local and testing, is derived by the clear-key Fake).
 *
 * @property string $key_id
 * @property string $media_id
 * @property string $label
 * @property string $provider
 * @property CarbonImmutable $created_at
 */
final class DrmKey extends Model
{
    public const null UPDATED_AT = null;

    public $incrementing = false;

    protected $table = 'drm_keys';

    protected $primaryKey = 'key_id';

    protected $keyType = 'string';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
