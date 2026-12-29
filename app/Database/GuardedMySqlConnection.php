<?php

namespace App\Database;

use Illuminate\Database\MySqlConnection;
use PDOException;

/**
 * MariaDB has nothing that is checked at the moment of saving, so the rule "every journal entry balances by then" is asked here, right before the
 * COMMIT. The triggers of 2026_12_02_110000 keep one row per entry that says whether it balances, and remember the first entry this connection
 * opened. An entry written outside a transaction never gets here: its trigger refuses it.
 */
class GuardedMySqlConnection extends MySqlConnection
{
    use RollsBackRefusedCommits;

    protected function fireConnectionEvent($event)
    {
        if ($event === 'committing') {
            $this->refuseUnbalancedEntries();
        }

        return parent::fireConnectionEvent($event);
    }

    /** Asked past the query log: it is the database's own rule, not one of the page's questions. */
    private function refuseUnbalancedEntries(): void
    {
        $pdo = $this->getPdo();
        $first = $pdo->query('select @journal_first_open')->fetchColumn();
        if ($first === null || $first === false) {
            return;
        }

        $entry = $pdo->query('select min(entry_id) from journal_balance_gate where ok = 0 and entry_id >= '.(int) $first)->fetchColumn();
        $pdo->exec('set @journal_first_open = null');
        if ($entry === null || $entry === false) {
            return;
        }

        $message = "journal entry {$entry} does not balance: its lines do not add up to its total on both sides, so nothing was saved";
        $refusal = new PDOException("SQLSTATE[23000]: Integrity constraint violation: {$message}");
        $refusal->errorInfo = ['23000', 1644, $message];

        throw $refusal;
    }
}
