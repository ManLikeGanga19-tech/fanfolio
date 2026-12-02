<?php

declare(strict_types=1);

namespace App\Modules\Content\Filament\Studio;

use App\Modules\Content\Enums\PostStatus;
use App\Modules\Content\Enums\PostVisibility;
use App\Modules\Content\Models\Post;
use App\Modules\Media\Contracts\Data\LibraryItem;
use App\Modules\Media\Contracts\MediaLibrary;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Enums\Size;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;

/**
 * Canvas StudioLibrary (M4 PR 4b): the creator's posts, searchable by caption, in the
 * tabs All, Subscribers, Pay-per-view, Scheduled, Drafts and Vault (files in no post),
 * with files still moving through the pipeline shown as Processing cards. Likes, plays,
 * unlocks and earnings on the cards arrive with M5 and M6.
 */
final class LibraryPage extends Page
{
    public const int LIMIT = 60;

    public const array TABS = ['all', 'subscribers', 'ppv', 'scheduled', 'drafts', 'vault'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static ?string $navigationLabel = 'Content library';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Content library';

    protected static ?string $slug = 'library';

    protected string $view = 'content::studio.library';

    #[Url]
    public string $tab = 'all';

    #[Url(as: 'q')]
    public string $search = '';

    /** Canvas: "214 posts · 3 scheduled · 2 drafts". */
    public function getSubheading(): string
    {
        $counts = $this->counts();

        return $counts['posts'].($counts['posts'] === 1 ? ' post' : ' posts').' · '.$counts['scheduled'].' scheduled · '.$counts['drafts'].($counts['drafts'] === 1 ? ' draft' : ' drafts');
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [Action::make('newPost')->label('New post')->size(Size::Large)->url(url(config()->string('fanfolio.studio.path').'/upload'))];
    }

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, self::TABS, true) ? $tab : 'all';
    }

    /** @return array{posts: int, scheduled: int, drafts: int} */
    public function counts(): array
    {
        /** @var array<string, int> $byStatus */
        $byStatus = $this->mine()->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status')->all();

        return [
            'posts' => array_sum($byStatus),
            'scheduled' => (int) ($byStatus[PostStatus::Scheduled->value] ?? 0),
            'drafts' => (int) ($byStatus[PostStatus::Draft->value] ?? 0),
        ];
    }

    /** @return Collection<int, Post> */
    public function posts(): Collection
    {
        if ($this->tab === 'vault') {
            return new Collection;
        }

        $query = $this->mine();

        match ($this->tab) {
            'subscribers' => $query->where('visibility', PostVisibility::Subscribers),
            'ppv' => $query->where('visibility', PostVisibility::Ppv),
            'scheduled' => $query->where('status', PostStatus::Scheduled),
            'drafts' => $query->where('status', PostStatus::Draft),
            default => null,
        };

        if (trim($this->search) !== '') {
            $query->where('caption', 'ilike', '%'.addcslashes(trim($this->search), '%_\\').'%');
        }

        return $query->orderByRaw("CASE status WHEN 'scheduled' THEN 0 WHEN 'draft' THEN 1 ELSE 2 END")
            ->orderByDesc('published_at')
            ->latest('updated_at')
            ->limit(self::LIMIT)
            ->get();
    }

    /**
     * Each listed post's files, in order.
     *
     * @param  Collection<int, Post>  $posts
     * @return array<string, list<LibraryItem>>
     */
    public function filesOf(Collection $posts): array
    {
        $pairs = [];

        foreach (DB::table('post_media')->whereIn('post_id', $posts->modelKeys())->orderBy('position')->get(['post_id', 'media_id']) as $row) {
            if (is_string($row->post_id) && is_string($row->media_id)) {
                $pairs[] = [$row->post_id, $row->media_id];
            }
        }

        $found = app(MediaLibrary::class)->find(array_values(array_unique(array_column($pairs, 1))));
        $files = [];

        foreach ($pairs as [$postId, $mediaId]) {
            if (isset($found[$mediaId])) {
                $files[$postId][] = $found[$mediaId];
            }
        }

        return $files;
    }

    /**
     * Files still moving through the pipeline (on All), or files in no post (Vault).
     *
     * @return list<LibraryItem>
     */
    public function looseFiles(): array
    {
        if (! in_array($this->tab, ['all', 'vault'], true) || ($this->tab === 'all' && trim($this->search) !== '')) {
            return [];
        }

        $files = app(MediaLibrary::class)->ownedBy($this->creatorId());

        if ($this->tab === 'all') {
            return array_values(array_filter($files, static fn (LibraryItem $f): bool => in_array($f->status, ['uploaded', 'scanning', 'processing'], true)));
        }

        $inPosts = array_filter(DB::table('post_media')->whereIn('post_id', $this->mine()->select('id'))->pluck('media_id')->all(), is_string(...));

        return array_values(array_filter($files, static fn (LibraryItem $f): bool => ! in_array($f->id, $inPosts, true)));
    }

    /** "04:30" */
    public static function duration(?int $seconds): string
    {
        return $seconds === null ? '' : sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    /** @return Builder<Post> the creator's posts that still exist */
    private function mine(): Builder
    {
        return Post::query()->where('creator_id', $this->creatorId())->where('status', '!=', PostStatus::Removed);
    }

    private function creatorId(): string
    {
        $id = auth()->id();

        return is_string($id) ? $id : '';
    }
}
