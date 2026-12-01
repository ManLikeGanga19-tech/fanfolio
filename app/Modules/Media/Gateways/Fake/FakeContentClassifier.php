<?php

declare(strict_types=1);

namespace App\Modules\Media\Gateways\Fake;

use App\Modules\Media\Contracts\ContentClassifier;
use App\Modules\Media\Contracts\Data\Classification;
use App\Modules\Media\Contracts\Data\ClassifierVerdict;
use App\Support\Gateways\FakeDriver;

/**
 * Allows everything unless a result was scripted for the object, or the file carries a
 * marker such as "FANFOLIO-FAKE-CLASSIFIER:review" (in an image comment or metadata), so a
 * walk-through can see each outcome with harmless test files.
 */
final class FakeContentClassifier implements ContentClassifier, FakeDriver
{
    public const string MARKER = 'FANFOLIO-FAKE-CLASSIFIER:';

    /** @var array<string, Classification> */
    private array $scripted = [];

    public function willReturn(string $objectKey, Classification $classification): self
    {
        $this->scripted[$objectKey] = $classification;

        return $this;
    }

    public function classify(string $objectKey, string $localPath): Classification
    {
        if (isset($this->scripted[$objectKey])) {
            return $this->scripted[$objectKey];
        }

        $head = is_file($localPath) ? (string) file_get_contents($localPath, length: 1024 * 1024) : '';

        return match (true) {
            str_contains($head, self::MARKER.'block') => new Classification(ClassifierVerdict::Block, 9_800, 0),
            str_contains($head, self::MARKER.'review') => new Classification(ClassifierVerdict::Review, 4_000, 6_000),
            default => new Classification(ClassifierVerdict::Allow, 0, 0),
        };
    }
}
