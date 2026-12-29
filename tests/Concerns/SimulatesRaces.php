<?php

namespace Tests\Concerns;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * Makes a "second request" win a race: right after the first query whose SQL contains $fragment has run, $insert runs once, the way
 * another request's insert would land between this request's lookup and its own insert. On Postgres the clash that follows aborts the
 * surrounding transaction unless the clashing insert has its own savepoint, so these tests prove the savepoints in CI's Postgres run.
 */
trait SimulatesRaces
{
    protected function raceAfterQuery(string $fragment, Closure $insert): void
    {
        $fired = false;

        DB::listen(function (QueryExecuted $query) use ($fragment, $insert, &$fired) {
            if ($fired || ! str_contains(str_replace('`', '"', $query->sql), $fragment)) {
                return;
            }
            $fired = true;
            $insert();
        });
    }
}
