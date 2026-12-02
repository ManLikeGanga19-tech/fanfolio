<?php

declare(strict_types=1);

namespace App\Modules\Content\Models;

use App\Modules\Content\Enums\PostStatus;
use App\Modules\Content\Enums\PostVisibility;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A creator's post (spec data model `posts`, D-27).
 *
 * @property string $id
 * @property string $creator_id
 * @property string|null $caption
 * @property PostVisibility $visibility
 * @property int|null $ppv_price_credits
 * @property bool $is_adult
 * @property PostStatus $status
 * @property CarbonImmutable|null $scheduled_for
 * @property CarbonImmutable|null $published_at
 * @property string $version_hash
 * @property string|null $attested_hash
 * @property CarbonImmutable|null $attested_at
 * @property string|null $blocked_reason
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class Post extends Model
{
    use HasUlids;

    protected $table = 'posts';

    protected $guarded = ['*'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'draft', 'is_adult' => false];

    /**
     * The post's files in order.
     *
     * @return list<string>
     */
    public function mediaIds(): array
    {
        /** @var list<string> */
        return DB::table('post_media')->where('post_id', $this->id)->orderBy('position')->pluck('media_id')->all();
    }

    /** @param  list<string>  $mediaIds */
    public function syncMedia(array $mediaIds): void
    {
        DB::table('post_media')->where('post_id', $this->id)->delete();
        DB::table('post_media')->insert(array_map(fn (string $id, int $i): array => ['post_id' => $this->id, 'media_id' => $id, 'position' => $i], $mediaIds, array_keys($mediaIds)));
    }

    /** The confirmation (D-27) covers exactly this version. */
    public function attested(): bool
    {
        return $this->attested_hash !== null && hash_equals($this->attested_hash, $this->version_hash);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'visibility' => PostVisibility::class,
            'status' => PostStatus::class,
            'ppv_price_credits' => 'integer',
            'is_adult' => 'boolean',
            'scheduled_for' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'attested_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
