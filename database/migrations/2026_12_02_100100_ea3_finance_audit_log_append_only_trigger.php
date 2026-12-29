<?php

use App\Support\Database\Guards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EA-3 (D-03): finance_audit_log is evidence, so the database refuses to change or remove a row, not only the model.
 *
 * Two narrow exceptions keep the foreign keys on users working when a person is deleted:
 *  - the cascade that removes a deleted person's own personal-ledger rows (user_id) is allowed once that user row is gone;
 *  - the "set null" that clears actor_user_id of a deleted actor is allowed only when nothing else in the row changes.
 * Company rows (no user_id) can never be deleted, and no other column can be updated.
 *
 * SQLite and PostgreSQL both get it. SQLite compares the columns that existed when this migration ran.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('finance_audit_log')) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION finance_audit_log_refuse_change() RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.user_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM users WHERE id = OLD.user_id) THEN
            RETURN OLD;
        END IF;
        RAISE EXCEPTION 'finance_audit_log rows are evidence and cannot be deleted';
    END IF;

    IF NEW.actor_user_id IS NULL AND OLD.actor_user_id IS NOT NULL
        AND (to_jsonb(NEW) - 'actor_user_id') = (to_jsonb(OLD) - 'actor_user_id')
        AND NOT EXISTS (SELECT 1 FROM users WHERE id = OLD.actor_user_id) THEN
        RETURN NEW;
    END IF;

    RAISE EXCEPTION 'finance_audit_log rows are evidence and cannot be updated';
END;
$$ LANGUAGE plpgsql
SQL);
            DB::unprepared('CREATE TRIGGER finance_audit_log_refuse_update BEFORE UPDATE ON finance_audit_log FOR EACH ROW EXECUTE FUNCTION finance_audit_log_refuse_change()');
            DB::unprepared('CREATE TRIGGER finance_audit_log_refuse_delete BEFORE DELETE ON finance_audit_log FOR EACH ROW EXECUTE FUNCTION finance_audit_log_refuse_change()');

            return;
        }

        $same = collect(Schema::getColumnListing('finance_audit_log'))->reject(fn ($c) => $c === 'actor_user_id')
            ->map(fn ($c) => "NEW.\"{$c}\" IS OLD.\"{$c}\"")->implode(' AND ');

        Guards::install(<<<SQL
CREATE TRIGGER finance_audit_log_refuse_update BEFORE UPDATE ON finance_audit_log
WHEN NOT (NEW.actor_user_id IS NULL AND OLD.actor_user_id IS NOT NULL AND {$same} AND NOT EXISTS (SELECT 1 FROM users WHERE id = OLD.actor_user_id))
BEGIN SELECT RAISE(ABORT, 'finance_audit_log rows are evidence and cannot be updated'); END
SQL);
        Guards::install(<<<'SQL'
CREATE TRIGGER finance_audit_log_refuse_delete BEFORE DELETE ON finance_audit_log
WHEN NOT (OLD.user_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM users WHERE id = OLD.user_id))
BEGIN SELECT RAISE(ABORT, 'finance_audit_log rows are evidence and cannot be deleted'); END
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS finance_audit_log_refuse_update'.(DB::getDriverName() === 'pgsql' ? ' ON finance_audit_log' : ''));
        DB::unprepared('DROP TRIGGER IF EXISTS finance_audit_log_refuse_delete'.(DB::getDriverName() === 'pgsql' ? ' ON finance_audit_log' : ''));

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS finance_audit_log_refuse_change()');
        }
    }
};
