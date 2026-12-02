<?php

declare(strict_types=1);

use App\Modules\Content\Http\Controllers\PostController;
use Illuminate\Support\Facades\Route;

// Spec "API contracts" POST /studio/posts (M4 PR 4a). The web group already enforces an
// active device and MFA; the Action checks the creator may publish on every call.
Route::middleware(['auth', 'throttle:content-posts'])
    ->post(config()->string('fanfolio.studio.path').'/posts', [PostController::class, 'store'])
    ->name('content.posts.store');
