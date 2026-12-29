<?php

use App\Support\Database\Guards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * EA-2 (M-04, M-10): production runs on SQLite, which had none of PostgreSQL's database-level journal guarantees.
 *
 * SQLite (this migration adds):
 *  - journal_lines_within_total: no side of an entry (debits, credits) may ever exceed the entry's total_cents. A line added
 *    to an entry that is already complete therefore always fails, which is the insert-into-posted guard.
 *  - journal_balance_gate: SQLite has no deferred triggers, so the "every entry balances by commit" rule is a deferred
 *    foreign key. Triggers keep one gate row per entry (ok = 1 when it has at least two lines and debits = credits = total,
 *    else 0). A row with ok = 0 breaks the deferred key, and the transaction cannot commit while one exists. Existing
 *    entries have no gate row and are not touched; finance:gl:verify still checks them.
 *  No scan is held: each trigger reads only the lines of the one entry being written.
 *
 * MariaDB gets the same triggers and the same table. It has no deferred keys, so the table is asked right before every COMMIT by the application's
 * own connection (GuardedMySqlConnection), and an entry written outside a transaction is refused at once, because nothing would ask later.
 *
 * PostgreSQL: the existing deferred balance trigger also compares the debit side with the entry's total_cents.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->sqliteUp();

            return;
        }

        if (Guards::onMariaDb()) {
            $this->mariaDbUp();

            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared($this->pgFunction(withTotal: true));
        }
    }

    public function down(): void
    {
        if (Guards::inTriggers()) {
            foreach (['journal_entries_in_transaction', 'journal_entries_gate_open', 'journal_lines_within_total', 'journal_lines_gate_update'] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
            DB::unprepared('DROP TABLE IF EXISTS journal_balance_gate');
            DB::unprepared('DROP TABLE IF EXISTS journal_balance_ok');

            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared($this->pgFunction(withTotal: false));
        }
    }

    private function sqliteUp(): void
    {
        DB::unprepared('CREATE TABLE IF NOT EXISTS journal_balance_ok (v INTEGER NOT NULL PRIMARY KEY)');
        DB::unprepared('INSERT OR IGNORE INTO journal_balance_ok (v) VALUES (1)');
        DB::unprepared('CREATE TABLE IF NOT EXISTS journal_balance_gate (entry_id INTEGER NOT NULL PRIMARY KEY, ok INTEGER NOT NULL REFERENCES journal_balance_ok (v) DEFERRABLE INITIALLY DEFERRED)');

        [$sides, $credits, $total, $complete] = $this->sums();

        // A new entry is unbalanced until its lines arrive.
        DB::unprepared('CREATE TRIGGER IF NOT EXISTS journal_entries_gate_open AFTER INSERT ON journal_entries BEGIN INSERT OR REPLACE INTO journal_balance_gate (entry_id, ok) VALUES (NEW.id, 0); END');

        Guards::install($this->withinTotal($sides, $credits, $total));

        DB::unprepared("CREATE TRIGGER IF NOT EXISTS journal_lines_gate_update AFTER INSERT ON journal_lines BEGIN INSERT OR REPLACE INTO journal_balance_gate (entry_id, ok) VALUES (NEW.journal_entry_id, {$complete}); END");
    }

    private function mariaDbUp(): void
    {
        DB::unprepared('CREATE TABLE IF NOT EXISTS journal_balance_ok (v INTEGER NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        DB::unprepared('INSERT IGNORE INTO journal_balance_ok (v) VALUES (1)');
        DB::unprepared('CREATE TABLE IF NOT EXISTS journal_balance_gate (entry_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, ok INTEGER NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

        [$sides, $credits, $total, $complete] = $this->sums();

        DB::unprepared("CREATE TRIGGER IF NOT EXISTS journal_entries_in_transaction BEFORE INSERT ON journal_entries FOR EACH ROW IF @@in_transaction = 0 THEN SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = 'a journal entry is saved together with its lines, in one transaction'; END IF");
        DB::unprepared('CREATE TRIGGER IF NOT EXISTS journal_entries_gate_open AFTER INSERT ON journal_entries FOR EACH ROW BEGIN REPLACE INTO journal_balance_gate (entry_id, ok) VALUES (NEW.id, 0); SET @journal_first_open = LEAST(NEW.id, COALESCE(@journal_first_open, NEW.id)); END');

        Guards::install($this->withinTotal($sides, $credits, $total));

        DB::unprepared("CREATE TRIGGER IF NOT EXISTS journal_lines_gate_update AFTER INSERT ON journal_lines FOR EACH ROW REPLACE INTO journal_balance_gate (entry_id, ok) VALUES (NEW.journal_entry_id, {$complete})");
    }

    /** @return array{string, string, string, string} what the entry of this line adds up to: debits, credits, its total, and whether it is complete */
    private function sums(): array
    {
        $sides = '(SELECT COALESCE(SUM(debit_cents), 0) FROM journal_lines WHERE journal_entry_id = NEW.journal_entry_id)';
        $credits = '(SELECT COALESCE(SUM(credit_cents), 0) FROM journal_lines WHERE journal_entry_id = NEW.journal_entry_id)';
        $total = '(SELECT total_cents FROM journal_entries WHERE id = NEW.journal_entry_id)';

        $complete = "CASE WHEN {$sides} = {$credits} AND {$sides} = {$total} AND (SELECT COUNT(*) FROM journal_lines WHERE journal_entry_id = NEW.journal_entry_id) >= 2 THEN 1 ELSE 0 END";

        return [$sides, $credits, $total, $complete];
    }

    private function withinTotal(string $sides, string $credits, string $total): string
    {
        return "CREATE TRIGGER IF NOT EXISTS journal_lines_within_total AFTER INSERT ON journal_lines WHEN {$sides} > {$total} OR {$credits} > {$total} BEGIN SELECT RAISE(ABORT, 'journal rows are append-only: an entry cannot take more lines than its total (a posted entry is never added to)'); END";
    }

    private function pgFunction(bool $withTotal): string
    {
        $declare = $withTotal ? "\n    t numeric;" : '';
        $total = $withTotal
            ? "\n    IF TG_TABLE_NAME = 'journal_entries' THEN\n        t := NEW.total_cents;\n    ELSE\n        SELECT total_cents INTO t FROM journal_entries WHERE id = eid;\n    END IF;\n"
            : '';
        $test = $withTotal ? 'n < 2 OR d <> c OR d <> t' : 'n < 2 OR d <> c';
        $message = $withTotal ? "journal entry % does not balance (debits %, credits %, total %, % line(s))', eid, d, c, t, n" : "journal entry % does not balance (debits %, credits %, % line(s))', eid, d, c, n";

        return <<<SQL
CREATE OR REPLACE FUNCTION journal_entry_must_balance() RETURNS trigger AS \$\$
DECLARE
    eid bigint;
    d numeric;
    c numeric;
    n integer;{$declare}
BEGIN
    IF TG_TABLE_NAME = 'journal_entries' THEN
        eid := NEW.id;
    ELSE
        eid := NEW.journal_entry_id;
    END IF;

    SELECT COALESCE(SUM(debit_cents), 0), COALESCE(SUM(credit_cents), 0), COUNT(*) INTO d, c, n
    FROM journal_lines WHERE journal_entry_id = eid;
{$total}
    IF {$test} THEN
        RAISE EXCEPTION '{$message}
            USING ERRCODE = 'integrity_constraint_violation';
    END IF;

    RETURN NULL;
END;
\$\$ LANGUAGE plpgsql
SQL;
    }
};
