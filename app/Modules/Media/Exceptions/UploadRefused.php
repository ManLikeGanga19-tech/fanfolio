<?php

declare(strict_types=1);

namespace App\Modules\Media\Exceptions;

use App\Modules\Media\Enums\MediaKind;
use RuntimeException;

/**
 * Why an upload step was refused. `code` is the stable problem+json code (spec "API
 * contracts"); the message is shown to the creator as written.
 */
final class UploadRefused extends RuntimeException
{
    private function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function notAllowed(): self
    {
        return new self('not_allowed', 403, 'Only verified creators can upload.');
    }

    public static function notFound(): self
    {
        return new self('not_found', 404, 'That upload was not found.');
    }

    public static function invalid(string $message): self
    {
        return new self('invalid_request', 422, $message);
    }

    public static function unsupportedType(): self
    {
        return new self('unsupported_type', 422, 'This file type is not supported. Upload a video, photo or audio file.');
    }

    public static function tooLarge(MediaKind $kind): self
    {
        return new self('too_large', 422, 'This '.$kind->label().' is larger than '.self::size($kind->maxBytes()).'.');
    }

    public static function tooManyAtOnce(int $limit): self
    {
        return new self('too_many_uploads', 429, "You can upload {$limit} files at a time. Wait for some to finish.");
    }

    public static function notUploading(): self
    {
        return new self('upload_closed', 409, 'This upload has already finished or stopped.');
    }

    public static function incomplete(): self
    {
        return new self('upload_incomplete', 409, "The upload didn't finish. Try again.");
    }

    /** "20 GB", "200 MB": limits are whole binary units. */
    public static function size(int $bytes): string
    {
        $gb = 1024 * 1024 * 1024;

        return $bytes >= $gb ? intdiv($bytes, $gb).' GB' : intdiv($bytes, 1024 * 1024).' MB';
    }
}
