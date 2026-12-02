<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M4 PR 4a (D-27): posts and the files in them (spec data model `posts`, `post_media`).
 * Creator and media ids belong to Identity and Media: no foreign keys across modules.
 * New tables only, so reversible and safe to deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('posts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('creator_id');
            $table->text('caption')->nullable();
            $table->string('visibility', 12);
            // Credits are the wallet's minor unit (100 = $1): an integer, never a float.
            $table->integer('ppv_price_credits')->nullable();
            $table->boolean('is_adult')->default(false);
            $table->string('status', 10)->default('draft');
            // Null on a scheduled post: publish as soon as every file is ready.
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('published_at')->nullable();
            // D-32: SHA-256 of the media ids, caption, visibility, price and adult flag.
            $table->char('version_hash', 64);
            // D-27: "only I appear, and everyone was 18 or older", for this exact version.
            $table->char('attested_hash', 64)->nullable();
            $table->timestamp('attested_at')->nullable();
            // Why a scheduled post went back to draft instead of publishing.
            $table->string('blocked_reason', 30)->nullable();
            $table->timestamps();

            $table->index(['creator_id', 'created_at']);
        });

        DB::statement('CREATE INDEX posts_creator_published_index ON posts (creator_id, published_at DESC)');
        DB::statement("CREATE INDEX posts_published_index ON posts (published_at DESC) WHERE status = 'published'");
        DB::statement("CREATE INDEX posts_scheduled_index ON posts (scheduled_for) WHERE status = 'scheduled'");
        DB::statement("ALTER TABLE posts ADD CONSTRAINT posts_visibility_check CHECK (visibility IN ('free', 'subscribers', 'ppv'))");
        DB::statement("ALTER TABLE posts ADD CONSTRAINT posts_status_check CHECK (status IN ('draft', 'scheduled', 'published', 'removed'))");
        DB::statement("ALTER TABLE posts ADD CONSTRAINT posts_price_check CHECK ((visibility = 'ppv' AND ppv_price_credits > 0) OR (visibility <> 'ppv' AND ppv_price_credits IS NULL))");

        Schema::create('post_media', function (Blueprint $table): void {
            $table->ulid('post_id');
            $table->ulid('media_id')->index();
            $table->smallInteger('position');

            $table->primary(['post_id', 'media_id']);
            $table->unique(['post_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('post_media');
        Schema::dropIfExists('posts');
    }
};
