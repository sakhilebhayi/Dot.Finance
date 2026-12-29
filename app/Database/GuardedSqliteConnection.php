<?php

namespace App\Database;

use Illuminate\Database\SQLiteConnection;

/**
 * SQLite refuses a COMMIT that would leave a deferred foreign key broken (the journal balance gate, EA-2) and, as the
 * SQLite documentation says, leaves the transaction open afterwards. It is rolled back here.
 */
class GuardedSqliteConnection extends SQLiteConnection
{
    use RollsBackRefusedCommits;
}
