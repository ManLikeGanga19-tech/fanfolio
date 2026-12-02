{{-- Canvas StudioUpload (M4 PR 1): drop zone and per-file progress. The post form arrives with M4 PR 4. --}}
@php
    use App\Modules\Media\Enums\MediaStatus;
    use App\Modules\Media\Filament\Studio\UploadPage;
    $files = $this->files();
    $settings = $this->uploadSettings();
    $polling = $files->contains(fn ($asset) => $asset->status->inProgress());
    $pill = 'inline-flex h-7 items-center gap-1.5 whitespace-nowrap rounded-full bg-surface-raised px-2.5 text-small font-semibold';
    // The canvas steps after the upload: Scanned → Transcoding → Encrypt → Ready.
    $steps = static function (MediaStatus $status, ?string $stage, ?int $percent): array {
        $names = [['Waiting to scan', 'Scanning', '✓ Scanned'], ['Transcoding', 'Transcoding', '✓ Transcoded'], ['Encrypt', 'Encrypting', '✓ Encrypted'], ['Ready', 'Ready', '✓ Ready']];
        // Index of the step in progress: uploaded and scanning → 0, processing → 1 (transcoding)
        // or 2 (encrypting), ready → all done.
        $current = match ($status) {
            MediaStatus::Uploaded, MediaStatus::Scanning => 0,
            MediaStatus::Processing => $stage === 'encrypting' ? 2 : 1,
            default => 4,
        };
        $out = [];
        foreach ($names as $i => [$waiting, $doing, $done]) {
            $out[] = match (true) {
                $i < $current || $current === 4 => ['label' => $done, 'state' => 'done'],
                $i === $current => ['label' => match (true) {
                    $status === MediaStatus::Uploaded => $waiting,
                    $i === 1 && $percent !== null => "{$doing} {$percent}%",
                    default => $doing,
                }, 'state' => 'current'],
                default => ['label' => $names[$i][0], 'state' => 'todo'],
            };
        }
        return $out;
    };
@endphp
<x-filament-panels::page>
    {{-- Canvas: the drop zone and files on the left, the post details (Content module) beside them. --}}
    <div class="grid items-start gap-6 lg:grid-cols-2">
    <div class="flex min-w-0 flex-col gap-4 lg:col-start-1 lg:row-start-1">
        <label for="media-files" data-media-drop
            class="flex min-h-60 cursor-pointer flex-col items-center justify-center gap-2.5 rounded-lg border-[1.5px] border-dashed border-border-strong bg-surface px-6 py-8 text-center transition-colors focus-within:border-brand focus-within:ring-2 focus-within:ring-brand data-dragging:border-brand data-dragging:bg-surface-raised">
            <x-ui.illustration name="upload-media" :size="96" />
            <span class="font-display text-h3">Drop photos or videos here</span>
            <span class="text-small text-ink-muted">
                or <span class="font-semibold text-brand underline">browse</span> · up to {{ $settings['limits']['video']['size'] }} per video, {{ $settings['limits']['image']['size'] }} per photo<br>
                Uploads go straight to encrypted storage
            </span>
            <input id="media-files" type="file" multiple class="sr-only"
                accept="{{ collect(array_keys($settings['types']))->map(fn ($e) => '.'.$e)->implode(',') }}"
                data-media-upload="{{ json_encode($settings, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) }}">
        </label>

        {{-- Owned by resources/js/studio-upload.js: messages and the files the browser is sending
             right now. Livewire leaves it alone, so a refresh never wipes them. --}}
        <div wire:ignore class="flex flex-col gap-3">
            <p id="media-upload-message" class="text-small text-danger empty:hidden" role="alert" data-media-message></p>
            <ul class="flex flex-col gap-3 empty:hidden" aria-label="Uploading" data-media-live></ul>
        </div>

        <ul class="flex flex-col gap-3" aria-label="Your uploads" @if ($polling) wire:poll.5s @endif>
            @foreach ($files as $file)
                @php
                    $stopped = $file->status === MediaStatus::Uploading;
                    $duplicate = $file->status === MediaStatus::Removed;
                    $removable = $stopped || $duplicate || in_array($file->status, [MediaStatus::Failed, MediaStatus::Rejected], true);
                    // What the scan found, in the creator's words (M4 PR 2a). A quarantine says no more.
                    $rejected = match ($file->failure) {
                        'malware' => 'This file failed the security scan and was deleted.',
                        'removed_by_moderator' => "A moderator removed this file. It can't be used on FanFolio.",
                        'type_mismatch' => "This file isn't the type its name says. Export it again and upload it.",
                        default => "We couldn't read this file. Export it as MP4, JPG, PNG or MP3 and upload it again.",
                    };
                @endphp
                <li wire:key="media-{{ $file->id }}" class="flex flex-col gap-3 rounded-lg border border-border bg-surface p-5">
                    <div class="flex items-center gap-3">
                        <span class="flex size-12 flex-none items-center justify-center rounded-md bg-surface-raised text-ink-muted" aria-hidden="true">
                            <x-filament::icon :icon="match ($file->kind->value) { 'video' => 'heroicon-o-film', 'image' => 'heroicon-o-photo', default => 'heroicon-o-musical-note' }" class="size-6" />
                        </span>
                        <div class="min-w-0 flex-1">
                            <strong class="block truncate">{{ $file->filename }}</strong>
                            <p class="text-small text-ink-muted">{{ UploadPage::sizeLabel($file->size_bytes) }}</p>
                        </div>
                        @if ($removable)
                            <button type="button" wire:click="remove('{{ $file->id }}')" class="min-h-11 rounded-md px-3 font-semibold text-ink-muted hover:text-ink">
                                Remove<span class="sr-only"> {{ $file->filename }}</span>
                            </button>
                        @endif
                    </div>

                    @if ($stopped)
                        <p class="text-small text-warning">Upload stopped. Choose the file again to upload it.</p>
                    @elseif ($file->status === MediaStatus::Failed)
                        <p class="text-small text-danger">{{ match ($file->failure) {
                            'scan_failed' => "The safety scan didn't finish. Remove it and upload the file again.",
                            'transcode_failed', 'package_failed', 'processing_failed' => "We couldn't prepare this file for playback. Export it again as MP4, JPG or MP3, remove this one and upload it again.",
                            default => "The upload didn't finish. Remove it and try again.",
                        } }}</p>
                    @elseif ($duplicate)
                        <div class="flex flex-wrap gap-2"><span class="{{ $pill }} text-ink-muted">Already uploaded</span></div>
                        <p class="text-small text-ink-muted">This file is already in your uploads, so this copy wasn't kept.</p>
                    @elseif ($file->status === MediaStatus::Review)
                        <div class="flex flex-wrap gap-2"><span class="{{ $pill }} text-warning">In review</span></div>
                        <p class="text-small text-ink-muted">A moderator is checking this file before it can be used.</p>
                    @elseif ($file->status === MediaStatus::Rejected)
                        <div class="flex flex-wrap gap-2"><span class="{{ $pill }} text-danger">Not accepted</span></div>
                        <p class="text-small text-ink-muted">{{ $rejected }}</p>
                    @elseif ($file->status === MediaStatus::Quarantined)
                        <div class="flex flex-wrap gap-2"><span class="{{ $pill }} text-danger">Not accepted</span></div>
                        <p class="text-small text-ink-muted">This file can't be used on FanFolio.</p>
                    @else
                        <ol class="flex flex-wrap gap-2" aria-label="Progress">
                            @foreach ($steps($file->status, $file->processing_stage, $file->processing_percent) as $step)
                                <li @class([
                                    $pill,
                                    'text-success' => $step['state'] === 'done',
                                    'border-[1.5px] border-brand' => $step['state'] === 'current',
                                    'text-ink-muted' => $step['state'] === 'todo',
                                ]) @if ($step['state'] === 'current') aria-current="step" @endif>{{ $step['label'] }}</li>
                            @endforeach
                        </ol>
                        @if ($file->status->inProgress())
                            <p class="text-small text-ink-muted">This takes a few minutes. You can leave this page.</p>
                        @endif
                    @endif
                </li>
            @endforeach
        </ul>
    </div>

    @livewire('content.post-form', ['post' => $this->editing])
    </div>
</x-filament-panels::page>
