<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M4 PR 2a: a case opened by the media scan names the file it is about (a Media id; no
 * foreign key across modules). Nullable column, no default: a metadata-only change on
 * Postgres, safe for zero-downtime deploys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('moderation_cases', function (Blueprint $table): void {
            $table->ulid('target_media_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('moderation_cases', function (Blueprint $table): void {
            $table->dropIndex(['target_media_id']);
            $table->dropColumn('target_media_id');
        });
    }
};
