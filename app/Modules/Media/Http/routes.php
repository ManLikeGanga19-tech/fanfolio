<?php

declare(strict_types=1);

use App\Modules\Media\Http\Controllers\UploadController;
use Illuminate\Support\Facades\Route;

// Spec "API contracts" POST /studio/uploads (M4 PR 1): direct multipart uploads from the
// Studio upload screen. The web group already enforces an active device and MFA; the
// Action checks the creator may publish on every call.
Route::middleware('auth')->prefix(config()->string('fanfolio.studio.path').'/uploads')->name('media.uploads.')->group(function (): void {
    Route::post('/', [UploadController::class, 'store'])->middleware('throttle:media-uploads')->name('store');
    Route::post('/{media}/parts', [UploadController::class, 'parts'])->middleware('throttle:media-upload-parts')->name('parts');
    Route::post('/{media}/complete', [UploadController::class, 'complete'])->middleware('throttle:media-upload-parts')->name('complete');
    Route::delete('/{media}', [UploadController::class, 'destroy'])->middleware('throttle:media-upload-parts')->name('destroy');
});
