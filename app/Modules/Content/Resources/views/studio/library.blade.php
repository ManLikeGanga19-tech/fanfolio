{{-- Canvas StudioLibrary (M4 PR 4b). Likes, plays, unlocks and earnings on the cards arrive with M5 and M6. --}}
@php
    use App\Modules\Content\Enums\PostStatus;
    use App\Modules\Content\Enums\PostVisibility;
    use App\Modules\Content\Filament\Studio\LibraryPage;
    $zone = \Filament\Support\Facades\FilamentTimezone::get();
    $counts = $this->counts();
    $posts = $this->posts();
    $files = $this->filesOf($posts);
    $loose = $this->looseFiles();
    $newPost = url(config('fanfolio.studio.path').'/upload');
    $pill = 'inline-flex h-6 items-center rounded-full bg-surface-raised px-2.5 text-small font-semibold';
    $tabs = [
        'all' => 'All · '.$counts['posts'],
        'subscribers' => 'Subscribers',
        'ppv' => 'Pay-per-view',
        'scheduled' => 'Scheduled · '.$counts['scheduled'],
        'drafts' => 'Drafts · '.$counts['drafts'],
        'vault' => 'Vault',
    ];
    $kindName = ['video' => 'Video', 'image' => 'Photos', 'audio' => 'Audio'];
    $fileName = ['video' => 'Video', 'image' => 'Photo', 'audio' => 'Audio'];
    // What the bottom-left pill says about the post's files: "Video · 04:30", "8 photos", "Audio · 01:05".
    $summary = static function (array $items): string {
        if ($items === []) {
            return 'No files';
        }
        $first = $items[0];
        $extra = count($items) > 1 ? ' · +'.(count($items) - 1) : '';
        if (collect($items)->every(fn ($f) => $f->kind === 'image')) {
            return count($items).(count($items) === 1 ? ' photo' : ' photos');
        }
        return ($first->kind === 'audio' ? 'Audio' : ($first->kind === 'image' ? 'Photo' : 'Video')).($first->durationSeconds !== null ? ' · '.LibraryPage::duration($first->durationSeconds) : '').$extra;
    };
    $blocked = [
        'media_unusable' => "Couldn't publish: a file can't be used.",
        'not_allowed' => "Couldn't publish: your account can't publish right now.",
        'not_attested' => "Couldn't publish: confirm who is in the post.",
    ];
@endphp
<x-filament-panels::page>
    <div class="flex flex-col gap-6">
        <div class="flex flex-wrap items-center gap-3">
            <label class="flex h-11 min-w-0 flex-[1_1_260px] items-center gap-2 rounded-md border border-border-strong bg-surface-raised px-3.5 text-ink-muted">
                <x-filament::icon icon="heroicon-o-magnifying-glass" class="size-[18px] flex-none" />
                <span class="sr-only">Search captions</span>
                <input type="search" wire:model.live.debounce.300ms="search" placeholder="Search captions" class="h-full min-w-0 flex-1 border-0 bg-transparent p-0 text-ink placeholder:text-ink-muted focus:ring-0">
            </label>
            <div class="flex flex-wrap gap-2" role="group" aria-label="Filter posts">
                @foreach ($tabs as $key => $label)
                    <button type="button" wire:click="setTab('{{ $key }}')" aria-pressed="{{ $tab === $key ? 'true' : 'false' }}"
                        @class([
                            'h-9 rounded-full border px-3.5 text-small',
                            'border-brand bg-surface-raised font-semibold text-ink' => $tab === $key,
                            'border-border bg-bg text-ink-muted hover:text-ink' => $tab !== $key,
                        ])>{{ $label }}</button>
                @endforeach
            </div>
        </div>

        @if ($posts->isEmpty() && $loose === [])
            <div class="flex flex-col items-center gap-3 rounded-lg border border-border bg-surface px-6 py-12 text-center">
                <x-ui.illustration name="upload-media" :size="96" />
                <p class="font-display text-h3">{{ match ($tab) { 'vault' => 'Every upload is in a post', 'drafts' => 'No drafts', 'scheduled' => 'Nothing scheduled', default => trim($search) !== '' ? 'No posts match that search' : 'No posts yet' } }}</p>
                <a href="{{ $newPost }}" class="font-semibold text-brand">Make a new post</a>
            </div>
        @else
            <ul class="grid grid-cols-[repeat(auto-fill,minmax(220px,1fr))] gap-4" aria-label="Posts">
                @foreach ($posts as $post)
                    @php
                        $items = $files[$post->id] ?? [];
                        $kind = $post->status === PostStatus::Draft ? 'Draft' : ($kindName[$items[0]->kind ?? ''] ?? 'Post');
                        $title = $post->caption !== null ? \Illuminate\Support\Str::limit(strtok($post->caption, "\n") ?: $post->caption, 60) : ($post->status === PostStatus::Draft ? 'Untitled draft' : 'Untitled post');
                        $edit = $newPost.'?post='.$post->id;
                    @endphp
                    <li wire:key="post-{{ $post->id }}" @class(['flex flex-col overflow-hidden rounded-lg border bg-surface', 'border-brand' => $post->status === PostStatus::Scheduled, 'border-border' => $post->status !== PostStatus::Scheduled])>
                        <div class="relative flex aspect-[4/3] items-center justify-center bg-surface-raised text-ink-muted">
                            {{ $kind }}
                            <span class="{{ $pill }} absolute bottom-2.5 left-2.5 bg-black/70 text-ink">{{ $post->status === PostStatus::Draft ? 'Draft' : $summary($items) }}</span>
                            @if ($post->status === PostStatus::Scheduled)
                                <span class="{{ $pill }} absolute right-2.5 top-2.5 text-warning">Scheduled</span>
                            @elseif ($post->status === PostStatus::Published)
                                <span @class([$pill, 'absolute right-2.5 top-2.5', 'text-brand' => $post->visibility === PostVisibility::Ppv, 'text-success' => $post->visibility === PostVisibility::Free, 'text-ink' => $post->visibility === PostVisibility::Subscribers])>
                                    {{ match ($post->visibility) { PostVisibility::Ppv => 'PPV · '.number_format((int) $post->ppv_price_credits), PostVisibility::Free => 'Free teaser', PostVisibility::Subscribers => 'Subscribers' } }}
                                </span>
                            @endif
                        </div>
                        <div class="flex flex-col gap-1 px-3.5 py-3">
                            <strong class="text-[15px]">{{ $title }}</strong>
                            <span class="text-small text-ink-muted">
                                @if ($post->status === PostStatus::Published)
                                    {{ $post->published_at?->gt(now()->subDay()) ? $post->published_at->diffForHumans() : $post->published_at?->setTimezone($zone)->format('j M') }} ·
                                    <a href="{{ $edit }}" class="font-semibold text-brand">Edit<span class="sr-only"> {{ $title }}</span></a>
                                @elseif ($post->status === PostStatus::Scheduled)
                                    {{ $post->scheduled_for ? 'Goes live '.$post->scheduled_for->setTimezone($zone)->format('D j M, H:i') : 'Goes live when its files are ready' }} ·
                                    <a href="{{ $edit }}" class="font-semibold text-brand">Edit<span class="sr-only"> {{ $title }}</span></a>
                                @else
                                    {{ $blocked[$post->blocked_reason] ?? 'Edited '.$post->updated_at->diffForHumans() }} ·
                                    <a href="{{ $edit }}" class="font-semibold text-brand">Continue<span class="sr-only"> {{ $title }}</span></a>
                                @endif
                            </span>
                        </div>
                    </li>
                @endforeach

                @foreach ($loose as $file)
                    <li wire:key="file-{{ $file->id }}" class="flex flex-col overflow-hidden rounded-lg border border-border bg-surface">
                        <div class="relative flex aspect-[4/3] items-center justify-center bg-surface-raised text-ink-muted">
                            {{ $tab === 'vault' ? ($fileName[$file->kind] ?? 'File') : 'Processing' }}
                            <span class="{{ $pill }} absolute bottom-2.5 left-2.5 bg-black/70 text-ink">
                                {{ match (true) {
                                    $file->status === 'processing' && $file->processingStage === 'encrypting' => 'Encrypting',
                                    $file->status === 'processing' => 'Transcoding'.($file->processingPercent !== null ? ' · '.$file->processingPercent.'%' : ''),
                                    $file->status === 'ready' => ($fileName[$file->kind] ?? 'File').($file->durationSeconds !== null ? ' · '.LibraryPage::duration($file->durationSeconds) : ''),
                                    $file->status === 'review' => 'In review',
                                    default => 'Scanning',
                                } }}
                            </span>
                        </div>
                        <div class="flex flex-col gap-1 px-3.5 py-3">
                            <strong class="truncate text-[15px]">{{ $file->filename }}</strong>
                            <span class="text-small text-ink-muted">{{ $tab === 'vault' ? 'Not in a post' : 'Ready in a few minutes' }}</span>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</x-filament-panels::page>
