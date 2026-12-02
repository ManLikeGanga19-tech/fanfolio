<?php

declare(strict_types=1);

namespace App\Modules\Content\Http\Controllers;

use App\Modules\Content\Actions\Posts;
use App\Modules\Content\Enums\PostVisibility;
use App\Modules\Content\Exceptions\PostRefused;
use App\Modules\Content\Support\PostDraft;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Spec "API contracts": POST /studio/posts creates a post, and publishes or schedules it
 * (all or nothing). Session and CSRF, like the Studio panel. Errors are RFC 9457
 * problem+json with a stable code.
 */
final readonly class PostController
{
    public function __construct(private Posts $posts) {}

    public function store(Request $request): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'media_ids' => ['present', 'array', 'list'],
            'media_ids.*' => ['string', 'max:26'],
            'caption' => ['nullable', 'string'],
            'visibility' => ['required', 'string', 'in:free,subscribers,ppv'],
            'ppv_price_credits' => ['nullable', 'integer'],
            'is_adult' => ['required', 'boolean'],
            'action' => ['required', 'string', 'in:draft,publish,schedule'],
            'publish_at' => ['nullable', 'date'],
            'attest' => ['nullable', 'boolean'],
        ]);

        if ($data->fails()) {
            return $this->problem(PostRefused::invalid('Send the files, who can see it, the adult flag and what to do with the post.'));
        }

        /** @var list<string> $mediaIds */
        $mediaIds = array_values(array_filter((array) $request->input('media_ids'), is_string(...)));
        $draft = new PostDraft(
            $mediaIds,
            $request->filled('caption') ? $request->string('caption')->toString() : null,
            PostVisibility::from($request->string('visibility')->toString()),
            $request->filled('ppv_price_credits') ? $request->integer('ppv_price_credits') : null,
            $request->boolean('is_adult'),
        );

        try {
            $at = $request->filled('publish_at') ? CarbonImmutable::parse($request->string('publish_at')->toString()) : null;
        } catch (Throwable) {
            return $this->problem(PostRefused::invalid('Send the publish time as a date and time.'));
        }

        try {
            $post = $this->posts->submit($this->user($request), $draft, $request->string('action')->toString(), $at, $request->boolean('attest'));
        } catch (PostRefused $e) {
            return $this->problem($e);
        }

        return response()->json([
            'id' => $post->id,
            'status' => $post->status->value,
            'version_hash' => $post->version_hash,
            'scheduled_for' => $post->scheduled_for?->toIso8601String(),
            'published_at' => $post->published_at?->toIso8601String(),
        ], 201);
    }

    private function user(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : '';
    }

    private function problem(PostRefused $e): JsonResponse
    {
        return response()->json([
            'type' => 'about:blank',
            'title' => $e->getMessage(),
            'status' => $e->status,
            'code' => $e->errorCode,
        ], $e->status, ['Content-Type' => 'application/problem+json']);
    }
}
