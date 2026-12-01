<?php

declare(strict_types=1);

namespace App\Modules\Media\Enums;

enum MediaKind: string
{
    case Video = 'video';
    case Image = 'image';
    case Audio = 'audio';

    /** The largest file a creator may upload of this kind (D-29). */
    public function maxBytes(): int
    {
        return match ($this) {
            self::Video => config()->integer('fanfolio.media.limits.video_bytes'),
            self::Image => config()->integer('fanfolio.media.limits.image_bytes'),
            self::Audio => config()->integer('fanfolio.media.limits.audio_bytes'),
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Video => 'video',
            self::Image => 'photo',
            self::Audio => 'audio file',
        };
    }

    /**
     * The kind and stored content type for a file name, from the allow-list in config.
     *
     * @return array{0: self, 1: string}|null
     */
    public static function forFilename(string $filename): ?array
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        foreach (self::cases() as $kind) {
            $types = config('fanfolio.media.types.'.$kind->value);

            if (is_array($types) && isset($types[$extension]) && is_string($types[$extension])) {
                return [$kind, $types[$extension]];
            }
        }

        return null;
    }

    /** @return list<string> every allowed extension, for the file picker */
    public static function extensions(): array
    {
        $all = [];

        foreach (self::cases() as $kind) {
            $types = config('fanfolio.media.types.'.$kind->value);

            if (is_array($types)) {
                foreach (array_keys($types) as $extension) {
                    $all[] = (string) $extension;
                }
            }
        }

        return $all;
    }
}
