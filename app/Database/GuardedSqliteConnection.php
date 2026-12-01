<?php

namespace App\Database;

use Illuminate\Database\SQLiteConnection;
use Throwable;

/**
 * SQLite refuses a COMMIT that would leave a deferred foreign key broken (the journal balance gate, EA-2) and, as the
 * SQLite documentation says, leaves the transaction open afterwards. Laravel does not roll that back, so a long-lived
 * process (a queue worker, the scheduler) would carry on inside a ghost transaction and every later write would fail or
 * vanish. A refused commit is rolled back here, so the connection is clean and the error still reaches the caller.
 */
class GuardedSqliteConnection extends SQLiteConnection
{
    /** The path used by DB::transaction(). */
    protected function handleCommitTransactionException(Throwable $e, $currentAttempt, $maxAttempts)
    {
        $this->abandonRefusedCommit();

        parent::handleCommitTransactionException($e, $currentAttempt, $maxAttempts);
    }

    /** The path used by DB::beginTransaction() ... DB::commit(). */
    public function commit()
    {
        try {
            parent::commit();
        } catch (Throwable $e) {
            $this->abandonRefusedCommit();

            throw $e;
        }
    }

    private function abandonRefusedCommit(): void
    {
        $pdo = $this->pdo instanceof \PDO ? $this->pdo : null;

        if ($pdo === null || ! $pdo->inTransaction() || $this->transactions > 1) {
            return;
        }

        try {
            $pdo->rollBack();
        } catch (Throwable) {
            // the connection is already gone; the original error is the one that matters
        }

        $this->transactions = 1; // the callers decrement it
        $this->transactionsManager?->rollback($this->getName(), 0);
    }
}
