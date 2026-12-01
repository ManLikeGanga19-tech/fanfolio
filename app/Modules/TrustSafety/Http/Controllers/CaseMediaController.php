<?php

declare(strict_types=1);

namespace App\Modules\TrustSafety\Http\Controllers;

use App\Modules\Identity\Contracts\Accounts;
use App\Modules\Identity\Contracts\StaffAbility;
use App\Modules\Media\Contracts\Data\MediaStill;
use App\Modules\Media\Contracts\MediaReview;
use App\Modules\TrustSafety\Filament\Admin\ModerationBoard;
use App\Modules\TrustSafety\Models\ModerationCase;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * M4 PR 2c: the stills a moderator reviews a file from, inside the admin panel (MFA,
 * IP allow-list: EnsureAdminAccess). The blurred still for anyone working the queue; the
 * clear ones only after "Reveal (logged)" on that case, for 10 minutes. Never cached.
 * Files in quarantine have no stills at all.
 */
final readonly class CaseMediaController
{
    public function __construct(
        private Accounts $accounts,
        private MediaReview $media,
    ) {}

    public function __invoke(Request $request, string $case, string $still): Response
    {
        $staff = $request->user()?->getAuthIdentifier();

        if (! is_string($staff) || ! $this->accounts->can($staff, StaffAbility::WorkModeration)) {
            abort(403);
        }

        $found = ModerationCase::query()->whereKey($case)->first();

        if (! $found instanceof ModerationCase || ! $found->isPending() || $found->target_media_id === null) {
            abort(404);
        }

        if ($still !== 'blurred' && ! ModerationBoard::isRevealed($request->session(), $found->id)) {
            abort(403);
        }

        $image = $this->media->still($found->target_media_id, $still);

        if (! $image instanceof MediaStill) {
            abort(404);
        }

        return response($image->bytes, 200, [
            'Content-Type' => $image->contentType,
            'Cache-Control' => 'no-store, private',
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
