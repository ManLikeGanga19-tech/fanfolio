<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M4 PR 1: uploaded files and where each is in the pipeline (spec data model
 * `media_assets`). The scan, transcode and package columns are filled by PRs 2 and 3.
 * New table only. Owner ids are Identity account ids: no foreign keys across modules.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_assets', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('owner_id');
            $table->string('kind', 10);
            $table->string('purpose', 10)->default('post');
            $table->string('status', 15)->default('uploading');
            // The creator's own file name, for their library. Never part of a storage key.
            $table->string('filename', 255);
            $table->string('mime', 50);
            $table->bigInteger('size_bytes');
            $table->bigInteger('part_bytes');
            $table->integer('part_count');
            $table->string('original_key', 200);
            $table->string('multipart_upload_id', 500)->nullable();
            $table->integer('duration_s')->nullable();
            $table->integer('width')->nullable();
            $table->integer('height')->nullable();
            // Spec: unique(sha256), index(phash) for near-duplicate checks (D-28, PR 2).
            $table->char('sha256', 64)->nullable()->unique();
            $table->string('phash', 64)->nullable()->index();
            $table->jsonb('scan')->nullable();
            $table->string('failure', 200)->nullable();
            $table->timestamp('uploaded_at')->nullable();
            $table->timestamp('scanned_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamps();

            $table->index(['owner_id', 'created_at']);
            $table->index(['status', 'updated_at']);
        });

        DB::statement("ALTER TABLE media_assets ADD CONSTRAINT media_assets_kind_check CHECK (kind IN ('video', 'image', 'audio'))");
        DB::statement("ALTER TABLE media_assets ADD CONSTRAINT media_assets_purpose_check CHECK (purpose IN ('post', 'avatar', 'cover'))");
        DB::statement("ALTER TABLE media_assets ADD CONSTRAINT media_assets_status_check CHECK (status IN ('uploading', 'uploaded', 'scanning', 'processing', 'ready', 'review', 'quarantined', 'rejected', 'failed', 'cancelled', 'removed'))");
        DB::statement('ALTER TABLE media_assets ADD CONSTRAINT media_assets_size_check CHECK (size_bytes > 0 AND part_bytes > 0 AND part_count BETWEEN 1 AND 10000)');
    }

    public function down(): void
    {
        Schema::dropIfExists('media_assets');
    }
};
