<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Lets a test corrupt the books on purpose (to prove the verifier notices) by lifting the append-only and
 * balance triggers for the rest of the test's own transaction. The transaction is rolled back at the end of
 * the test, which restores the triggers (DDL is transactional on SQLite and PostgreSQL; for MariaDB see ChangesTablesInATest).
 */
trait LiftsJournalGuards
{
    use ChangesTablesInATest;

    protected function liftJournalGuards(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            foreach (['journal_lines_no_update', 'journal_lines_no_delete', 'journal_entries_no_delete', 'journal_entries_guard_update', 'journal_lines_within_total', 'journal_lines_gate_update', 'journal_entries_gate_open'] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }

            return;
        }

        if (DB::getDriverName() === 'mysql') {
            $this->changeTables(function (): void {
                foreach (DB::select("SELECT trigger_name AS name FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND event_object_table IN ('journal_entries', 'journal_lines')") as $trigger) {
                    DB::unprepared("DROP TRIGGER `{$trigger->name}`");
                }
            });

            return;
        }

        DB::statement('SET CONSTRAINTS ALL IMMEDIATE'); // flush pending deferred trigger events first, or ALTER TABLE is refused
        DB::unprepared('ALTER TABLE journal_lines DISABLE TRIGGER USER');
        DB::unprepared('ALTER TABLE journal_entries DISABLE TRIGGER USER');
    }
}
