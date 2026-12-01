<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D-17 and D-30 (amended 1 Dec 2026): a permanently banned person can never open an
 * account again. Only keyed hashes (HMAC) are stored, never the email, phone, document
 * number or IP itself (rule 10, rule 11). Email, phone and document block; an IP only
 * flags a sign-up for review. Rows are never edited or deleted: the ban is for good.
 * New table only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blocked_identities', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('kind', 10);
            $table->char('hash', 64);
            $table->string('action', 10);
            $table->ulid('source_user_id');
            $table->string('reason', 30);
            $table->timestamp('created_at');

            $table->unique(['kind', 'hash']);
            $table->index('source_user_id');
        });

        DB::statement("ALTER TABLE blocked_identities ADD CONSTRAINT blocked_identities_kind_check CHECK (kind IN ('email', 'phone', 'document', 'ip'))");
        DB::statement("ALTER TABLE blocked_identities ADD CONSTRAINT blocked_identities_action_check CHECK (action IN ('block', 'review'))");
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION blocked_identities_append_only() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'blocked_identities is append-only: a permanent ban is never lifted';
            END;
            $$
            SQL);
        DB::statement('CREATE TRIGGER blocked_identities_no_change BEFORE UPDATE OR DELETE ON blocked_identities FOR EACH ROW EXECUTE FUNCTION blocked_identities_append_only()');
        DB::statement('CREATE TRIGGER blocked_identities_no_truncate BEFORE TRUNCATE ON blocked_identities FOR EACH STATEMENT EXECUTE FUNCTION blocked_identities_append_only()');
    }

    public function down(): void
    {
        Schema::dropIfExists('blocked_identities');
        DB::statement('DROP FUNCTION IF EXISTS blocked_identities_append_only()');
    }
};
