<?php

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;

/**
 * SQLite and PostgreSQL undo a changed table or trigger together with the test's own transaction. MariaDB saves everything done so far as soon as
 * a table or trigger changes. There the test goes on in a new transaction, and the next test starts from freshly made tables.
 */
trait ChangesTablesInATest
{
    /**
     * @param  bool  $keep  the change may stay for the tests after this one, and nothing was written before it
     */
    protected function changeTables(callable $change, bool $keep = false): void
    {
        $change();

        if (DB::getDriverName() === 'mysql' && DB::transactionLevel() > 0 && ! DB::connection()->getPdo()->inTransaction()) {
            DB::connection()->getPdo()->beginTransaction();
            RefreshDatabaseState::$migrated = $keep && RefreshDatabaseState::$migrated;
        }
    }
}
