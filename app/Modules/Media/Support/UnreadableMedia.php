<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use RuntimeException;

/** The file is not a video, photo or audio file FFmpeg can read. */
final class UnreadableMedia extends RuntimeException {}
