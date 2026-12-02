{{-- Canvas StudioUpload, the post details (M4 PR 4b). Its root uses display: contents, so its two cards
     sit in the Upload page's grid: "People in this post" under the drop zone, the form beside it. --}}
@php
    use App\Modules\Content\Enums\PostStatus;
    use App\Modules\Content\Filament\Studio\LibraryPage;
    $pill = 'inline-flex h-7 items-center gap-1.5 whitespace-nowrap rounded-full bg-surface-raised px-2.5 text-small font-semibold';
    $card = 'flex flex-col rounded-lg border bg-surface p-5';
    $input = 'w-full rounded-md border border-border-strong bg-surface-raised px-3.5 font-normal text-ink focus:border-brand focus:ring-brand';
    $switch = 'relative flex h-6 w-11 shrink-0 items-center rounded-full bg-border-strong p-[3px] transition-colors peer-checked:bg-brand peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-focus after:size-[18px] after:rounded-full after:bg-ink after:transition-transform peer-checked:after:translate-x-5';
    $statusLabel = fn ($file) => match ($file->status) {
        'ready' => ['✓ Ready', 'text-success'],
        'review' => ['In review', 'text-warning'],
        'processing' => [$file->processingStage === 'encrypting' ? 'Encrypting' : 'Transcoding'.($file->processingPercent !== null ? " {$file->processingPercent}%" : ''), 'text-ink'],
        default => ['Scanning', 'text-ink'],
    };
    $choices = [
        'free' => ['Free teaser', 'Blurred preview for non-subscribers'],
        'subscribers' => ['Subscribers only', 'Included in the monthly subscription'],
        'ppv' => ['Pay-per-view', 'Everyone pays to unlock'],
    ];
    $live = $state === PostStatus::Published;
@endphp
<div class="contents" @if ($processing) wire:poll.5s @endif>
    <section aria-labelledby="people-heading" @class([$card, 'gap-3 lg:col-start-1', 'border-warning' => ! $attest, 'border-border' => $attest])>
        <h2 id="people-heading" class="font-display text-h3">People in this post</h2>
        <div class="flex items-center gap-3">
            <span class="flex size-9 flex-none items-center justify-center rounded-full bg-surface-raised text-small font-semibold" aria-hidden="true">{{ mb_strtoupper(mb_substr((string) auth()->user()?->getAttribute('username'), 0, 1)) }}</span>
            <strong class="flex-1">You</strong>
            <span class="{{ $pill }} {{ $attest ? 'text-success' : 'text-warning' }}">{{ $attest ? 'Verified · confirmed' : 'Verified · confirm below' }}</span>
        </div>
        <label class="flex cursor-pointer items-start gap-3 rounded-md bg-surface-raised p-3.5">
            <input type="checkbox" wire:model.live="attest" class="mt-0.5 size-5 flex-none rounded accent-brand" aria-describedby="attest-hint">
            <span><strong class="block">Only I appear in this post, and I was 18 or older when it was made.</strong>
                <span id="attest-hint" class="text-small text-ink-muted">This confirms this exact version. Changing the files, caption, who can see it, the price or the 18+ setting needs a new confirmation.</span></span>
        </label>
        <p class="text-small text-ink-muted">Tagging co-performers comes later. Until then, post only content in which you alone appear.</p>
    </section>

    <form wire:submit="publish" aria-label="Post details" class="{{ $card }} gap-4 border-border lg:col-start-2 lg:row-span-2 lg:row-start-1">
        @if ($live)
            <p class="rounded-md bg-surface-raised p-3 text-small" role="status">This post is live. Changing the files, caption, who can see it, the price or the 18+ setting takes it offline until you confirm and publish again.</p>
        @elseif ($state === PostStatus::Scheduled)
            <p class="rounded-md bg-surface-raised p-3 text-small" role="status">This post is scheduled.</p>
        @endif

        <fieldset class="flex flex-col gap-2">
            <legend class="mb-2 font-semibold">Files in this post</legend>
            @forelse ($files as $file)
                @php
                    [$label, $tone] = $statusLabel($file);
                @endphp
                <div wire:key="in-{{ $file->id }}" class="flex items-center gap-3 rounded-md border border-border bg-bg px-3.5 py-2">
                    <x-filament::icon :icon="match ($file->kind) { 'video' => 'heroicon-o-film', 'image' => 'heroicon-o-photo', default => 'heroicon-o-musical-note' }" class="size-5 flex-none text-ink-muted" />
                    <span class="min-w-0 flex-1 truncate">{{ $file->filename }}</span>
                    <span class="{{ $pill }} {{ $tone }}">{{ $label }}</span>
                    <button type="button" wire:click="removeFile('{{ $file->id }}')" class="min-h-11 px-2 font-semibold text-ink-muted hover:text-ink">Remove<span class="sr-only"> {{ $file->filename }}</span></button>
                </div>
            @empty
                <p class="text-small text-ink-muted">Drop files on the left. They join this post as they finish uploading.</p>
            @endforelse
            <button type="button" wire:click="$toggle('choosing')" class="self-start font-semibold text-brand" aria-expanded="{{ $choosing ? 'true' : 'false' }}">+ Add from your uploads</button>
            @if ($choosing)
                <div class="flex flex-col gap-1.5" aria-label="Your uploads">
                    @forelse ($available as $item)
                        <button type="button" wire:key="add-{{ $item->id }}" wire:click="addFile('{{ $item->id }}')" class="flex min-h-11 items-center gap-3 rounded-md px-3.5 text-left hover:bg-surface-raised">
                            <span class="font-semibold text-brand" aria-hidden="true">+</span><span class="min-w-0 flex-1 truncate">{{ $item->filename }}</span><span class="sr-only">Add to this post</span>
                        </button>
                    @empty
                        <p class="text-small text-ink-muted">No other uploads yet.</p>
                    @endforelse
                </div>
            @endif
        </fieldset>

        <div class="flex flex-col gap-2">
            <label for="post-caption" class="font-semibold">Caption</label>
            <textarea id="post-caption" wire:model="caption" rows="4" maxlength="{{ config('fanfolio.content.caption_max_chars') }}" class="{{ $input }} min-h-22 py-3"></textarea>
        </div>

        <fieldset class="flex flex-col gap-2">
            <legend class="mb-2 font-semibold">Who can see it</legend>
            @foreach ($choices as $value => [$title, $hint])
                <label wire:key="vis-{{ $value }}" class="flex min-h-14 cursor-pointer items-center gap-3 rounded-md border border-border bg-surface-raised px-3.5 py-3 has-checked:border-2 has-checked:border-brand">
                    <input type="radio" wire:model.live="visibility" value="{{ $value }}" class="size-5 accent-brand">
                    <span class="flex-1"><strong class="block">{{ $title }}</strong><span class="text-small text-ink-muted">{{ $hint }}</span></span>
                    @if ($value === 'ppv' && $visibility === 'ppv')
                        <span class="flex h-9 items-center gap-1.5 rounded-sm border border-border-strong px-2.5 text-small">
                            <input type="text" inputmode="numeric" wire:model="price" aria-label="Price in credits" placeholder="0" class="w-16 border-0 bg-transparent p-0 text-right text-ink focus:ring-0">credits
                        </span>
                    @endif
                </label>
            @endforeach
        </fieldset>

        <label class="flex cursor-pointer items-center gap-3">
            <span class="flex-1"><strong class="block">Contains adult content (18+)</strong><span id="adult-hint" class="text-small text-ink-muted">Shown only to age-verified fans</span></span>
            <input type="checkbox" role="switch" wire:model="isAdult" aria-describedby="adult-hint" class="peer sr-only">
            <span class="{{ $switch }}" aria-hidden="true"></span>
        </label>

        <div class="flex flex-col gap-2">
            <label for="post-publish-at" class="font-semibold">Publish at <span class="font-normal text-ink-muted">(optional, for Schedule)</span></label>
            <input id="post-publish-at" type="datetime-local" wire:model="publishAt" class="{{ $input }} h-12" aria-describedby="publish-at-hint">
            <p id="publish-at-hint" class="text-small text-ink-muted">Leave empty to publish as soon as every file is ready.</p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            @if ($allReady)
                <x-filament::button type="submit" size="lg">Publish</x-filament::button>
            @else
                <x-filament::button type="button" size="lg" color="gray" disabled>Publish (waiting for files)</x-filament::button>
            @endif
            <x-filament::button type="button" size="lg" color="gray" outlined wire:click="schedule">Schedule when ready</x-filament::button>
            <button type="button" wire:click="saveDraft" class="min-h-11 px-2 font-semibold text-brand">Save draft</button>
        </div>
        <p class="text-small text-ink-muted">Publishing unlocks once every file is scanned, encrypted and ready, and you have confirmed who is in the post.</p>

        @if (in_array($state, [PostStatus::Published, PostStatus::Scheduled, PostStatus::Draft], true))
            <div class="flex flex-wrap gap-4 border-t border-border pt-4">
                @if ($state !== PostStatus::Draft)
                    <button type="button" wire:click="unpublish" class="min-h-11 font-semibold text-ink-muted hover:text-ink">{{ $live ? 'Unpublish' : 'Cancel schedule' }}</button>
                @endif
                <button type="button" wire:click="deletePost" wire:confirm="Delete this post? It can't be brought back." class="min-h-11 font-semibold text-danger">Delete post</button>
                <a href="{{ LibraryPage::getUrl(panel: 'studio') }}" class="ms-auto min-h-11 content-center font-semibold text-brand">Content library</a>
            </div>
        @endif
    </form>
</div>
