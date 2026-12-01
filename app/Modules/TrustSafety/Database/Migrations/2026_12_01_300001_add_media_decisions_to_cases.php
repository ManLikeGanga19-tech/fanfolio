<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M4 PR 2c (canvas AdminModeration): decisions on a file in review: approve, remove,
 * remove + strike. Only the check constraint changes: no table rewrite.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE moderation_cases DROP CONSTRAINT moderation_cases_decision_check');
        DB::statement("ALTER TABLE moderation_cases ADD CONSTRAINT moderation_cases_decision_check CHECK (decision IS NULL OR decision IN ('no_action', 'warn', 'strike', 'suspend', 'escalate', 'permanent_ban', 'approve_media', 'remove_media', 'remove_media_strike'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE moderation_cases DROP CONSTRAINT moderation_cases_decision_check');
        DB::statement("ALTER TABLE moderation_cases ADD CONSTRAINT moderation_cases_decision_check CHECK (decision IS NULL OR decision IN ('no_action', 'warn', 'strike', 'suspend', 'escalate', 'permanent_ban'))");
    }
};
