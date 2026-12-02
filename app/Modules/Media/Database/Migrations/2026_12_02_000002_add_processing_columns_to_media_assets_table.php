<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M4 PR 3: where a file is in transcoding and packaging (canvas StudioUpload: "Transcoding
 * %", "Encrypt"), and its poster and blurred preview. Nullable columns only: no rewrite of
 * the table, safe for a zero-downtime deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_assets', function (Blueprint $table): void {
            $table->string('processing_stage', 12)->nullable();
            $table->smallInteger('processing_percent')->nullable();
            $table->string('poster_key', 200)->nullable();
            $table->string('preview_key', 200)->nullable();
        });

        DB::statement("ALTER TABLE media_assets ADD CONSTRAINT media_assets_processing_stage_check CHECK (processing_stage IS NULL OR processing_stage IN ('transcoding', 'encrypting'))");
        DB::statement('ALTER TABLE media_assets ADD CONSTRAINT media_assets_processing_percent_check CHECK (processing_percent IS NULL OR processing_percent BETWEEN 0 AND 100)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE media_assets DROP CONSTRAINT IF EXISTS media_assets_processing_percent_check');
        DB::statement('ALTER TABLE media_assets DROP CONSTRAINT IF EXISTS media_assets_processing_stage_check');

        Schema::table('media_assets', function (Blueprint $table): void {
            $table->dropColumn(['processing_stage', 'processing_percent', 'poster_key', 'preview_key']);
        });
    }
};
