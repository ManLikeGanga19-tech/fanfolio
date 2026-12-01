<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-08 (M4 PR 2d): the creator page's profile photo, once it passed the scan and was
 * published as a public image. Nullable column, no default: safe for zero-downtime deploys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('creators', function (Blueprint $table): void {
            $table->string('avatar_url', 300)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('creators', function (Blueprint $table): void {
            $table->dropColumn('avatar_url');
        });
    }
};
