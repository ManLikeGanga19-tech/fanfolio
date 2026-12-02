<?php

declare(strict_types=1);

namespace App\Modules\Content\Exceptions;

use RuntimeException;

/**
 * Why a post action was refused. `code` is the stable problem+json code (spec "API
 * contracts"); the message is shown to the creator as written.
 */
final class PostRefused extends RuntimeException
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
        return new self('not_allowed', 403, 'Only verified creators can post.');
    }

    public static function notFound(): self
    {
        return new self('not_found', 404, 'That post was not found.');
    }

    public static function invalid(string $message): self
    {
        return new self('invalid_request', 422, $message);
    }

    public static function closed(): self
    {
        return new self('post_closed', 409, "This post can't be changed that way now.");
    }

    public static function mediaNotReady(): self
    {
        return new self('media_not_ready', 409, 'Every file must finish processing before the post can publish.');
    }

    public static function mediaUnusable(): self
    {
        return new self('media_unusable', 409, "A file in this post can't be used. Remove it and try again.");
    }

    public static function notAttested(): self
    {
        return new self('not_attested', 409, 'Confirm that only you appear in this post and that you were 18 or older.');
    }
}
