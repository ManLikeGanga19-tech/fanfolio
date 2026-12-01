<?php

declare(strict_types=1);

namespace App\Modules\Media\Contracts;

use App\Modules\Media\Contracts\Data\Classification;

/**
 * AI classifier for apparent minors and nudity. Unclear results go to human review.
 * The media worker passes the object's key and the copy it downloaded.
 */
interface ContentClassifier
{
    public function classify(string $objectKey, string $localPath): Classification;
}
