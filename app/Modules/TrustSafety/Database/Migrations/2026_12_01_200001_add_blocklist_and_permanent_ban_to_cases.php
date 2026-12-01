<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M4 PR 2b (D-30): cases from the blocklist (a banned person's ID on a new account, or a
 * sign-up from their network) and the admin's "permanent ban" decision. Only the check
 * constraints change: no table rewrite. Reversible while no row uses the new values.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE moderation_cases DROP CONSTRAINT moderation_cases_source_check');
        DB::statement("ALTER TABLE moderation_cases ADD CONSTRAINT moderation_cases_source_check CHECK (source IN ('hash_match', 'ai_flag', 'user_report', 'staff_flag', 'consent_withdrawn', 'leak', 'blocklist'))");
        DB::statement('ALTER TABLE moderation_cases DROP CONSTRAINT moderation_cases_decision_check');
        DB::statement("ALTER TABLE moderation_cases ADD CONSTRAINT moderation_cases_decision_check CHECK (decision IS NULL OR decision IN ('no_action', 'warn', 'strike', 'suspend', 'escalate', 'permanent_ban'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE moderation_cases DROP CONSTRAINT moderation_cases_source_check');
        DB::statement("ALTER TABLE moderation_cases ADD CONSTRAINT moderation_cases_source_check CHECK (source IN ('hash_match', 'ai_flag', 'user_report', 'staff_flag', 'consent_withdrawn', 'leak'))");
        DB::statement('ALTER TABLE moderation_cases DROP CONSTRAINT moderation_cases_decision_check');
        DB::statement("ALTER TABLE moderation_cases ADD CONSTRAINT moderation_cases_decision_check CHECK (decision IS NULL OR decision IN ('no_action', 'warn', 'strike', 'suspend', 'escalate'))");
    }
};
