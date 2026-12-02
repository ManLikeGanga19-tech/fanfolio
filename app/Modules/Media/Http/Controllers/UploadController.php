<?php

declare(strict_types=1);

namespace App\Modules\Media\Http\Controllers;

use App\Modules\Media\Actions\Uploads;
use App\Modules\Media\Enums\MediaPurpose;
use App\Modules\Media\Exceptions\UploadRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Spec "API contracts": POST /studio/uploads creates a multipart upload and returns
 * pre-signed URLs. Called by the Studio upload screen's script (session and CSRF, as the
 * Studio panel). Errors are RFC 9457 problem+json with a stable code.
 */
final readonly class UploadController
{
    public function __construct(private Uploads $uploads) {}

    public function store(Request $request): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'filename' => ['required', 'string', 'max:1000'],
            'size' => ['required', 'integer', 'min:1'],
            // D-08: a profile photo or cover instead of post media.
            'purpose' => ['nullable', 'string', 'in:post,avatar,cover'],
        ]);

        if ($data->fails()) {
            return $this->problem(UploadRefused::invalid('Send the file name and size.'));
        }

        $purpose = MediaPurpose::tryFrom($request->string('purpose')->toString()) ?? MediaPurpose::Post;

        return $this->attempt(function () use ($request, $purpose): JsonResponse {
            $asset = $this->uploads->start($this->user($request), $request->string('filename')->toString(), $request->integer('size'), $purpose);

            return response()->json([
                'id' => $asset->id,
                'kind' => $asset->kind->value,
                'part_bytes' => $asset->part_bytes,
                'part_count' => $asset->part_count,
            ], 201);
        });
    }

    public function parts(Request $request, string $media): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'parts' => ['required', 'array', 'list'],
            'parts.*' => ['integer'],
        ]);

        if ($data->fails()) {
            return $this->problem(UploadRefused::invalid('Send the part numbers to sign.'));
        }

        /** @var list<int|string> $parts */
        $parts = (array) $request->input('parts');

        return $this->attempt(function () use ($request, $media, $parts): JsonResponse {
            $urls = $this->uploads->signParts($this->user($request), $media, array_map(intval(...), $parts));

            return response()->json([
                'urls' => array_map(static fn (int $part, string $url): array => ['part' => $part, 'url' => $url], array_keys($urls), $urls),
                'expires_in' => config()->integer('fanfolio.media.upload_url_ttl_minutes') * 60,
            ]);
        });
    }

    public function complete(Request $request, string $media): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'parts' => ['required', 'array', 'list'],
            'parts.*.part' => ['required', 'integer'],
            'parts.*.etag' => ['required', 'string', 'max:100'],
        ]);

        if ($data->fails()) {
            return $this->problem(UploadRefused::invalid('Send each part number with its ETag.'));
        }

        $parts = [];

        foreach ((array) $request->input('parts') as $part) {
            if (is_array($part) && is_numeric($part['part'] ?? null) && is_string($part['etag'] ?? null)) {
                $parts[] = ['part' => (int) $part['part'], 'etag' => $part['etag']];
            }
        }

        return $this->attempt(function () use ($request, $media, $parts): JsonResponse {
            $asset = $this->uploads->complete($this->user($request), $media, $parts);

            return response()->json(['id' => $asset->id, 'status' => $asset->status->value]);
        });
    }

    public function destroy(Request $request, string $media): JsonResponse
    {
        return $this->attempt(function () use ($request, $media): JsonResponse {
            $this->uploads->cancel($this->user($request), $media);

            return response()->json(null, 204);
        });
    }

    /**
     * @param  callable(): JsonResponse  $action
     */
    private function attempt(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (UploadRefused $e) {
            return $this->problem($e);
        }
    }

    private function user(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : '';
    }

    private function problem(UploadRefused $e): JsonResponse
    {
        return response()->json([
            'type' => 'about:blank',
            'title' => $e->getMessage(),
            'status' => $e->status,
            'code' => $e->errorCode,
        ], $e->status, ['Content-Type' => 'application/problem+json']);
    }
}
