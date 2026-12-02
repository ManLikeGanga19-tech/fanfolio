<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M4 PR 3: the encrypted renditions of each file and the DRM key ids they use (spec data
 * model `media_renditions`, `drm_keys`). Key ids only: key material never reaches the
 * database (spec "Package and encrypt"). New tables only, so reversible and safe to deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drm_keys', function (Blueprint $table): void {
            // 32 hex characters (the 16-byte KID in the init segments).
            $table->char('key_id', 32)->primary();
            $table->ulid('media_id')->index();
            // SD keys open renditions up to 480p and audio; HD keys only the rest, and a
            // software-DRM licence never carries them (spec "Fallback").
            $table->string('label', 2);
            $table->string('provider', 20);
            $table->timestamp('created_at');
        });

        DB::statement("ALTER TABLE drm_keys ADD CONSTRAINT drm_keys_label_check CHECK (label IN ('SD', 'HD'))");

        Schema::create('media_renditions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('media_id')->index();
            $table->string('stream', 5);
            // 240p–1080p by the picture's short side, or "audio".
            $table->string('profile', 10);
            // D-26: video is packaged twice, as variants a and b; photos and audio once.
            $table->char('variant', 1)->nullable();
            // The stream's playlist in the private media bucket; its init segment and
            // segments sit next to it.
            $table->string('manifest_key', 300);
            $table->char('drm_key_id', 32);
            $table->integer('width')->nullable();
            $table->integer('height')->nullable();
            $table->integer('bitrate_kbps');
            // Above the software-DRM cap (480p): only for hardware-backed DRM.
            $table->boolean('hardware_only');
            $table->timestamp('created_at');
        });

        DB::statement("ALTER TABLE media_renditions ADD CONSTRAINT media_renditions_stream_check CHECK (stream IN ('video', 'audio'))");
        DB::statement("ALTER TABLE media_renditions ADD CONSTRAINT media_renditions_variant_check CHECK (variant IS NULL OR variant IN ('a', 'b'))");
        DB::statement('CREATE UNIQUE INDEX media_renditions_unique ON media_renditions (media_id, stream, profile, variant) NULLS NOT DISTINCT');
    }

    public function down(): void
    {
        Schema::dropIfExists('media_renditions');
        Schema::dropIfExists('drm_keys');
    }
};
