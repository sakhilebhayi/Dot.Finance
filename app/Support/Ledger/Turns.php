<?php

namespace App\Support\Ledger;

use App\Models\Team;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Two people, or two clicks, changing the same thing at the same moment: the second waits for the first and then decides on what is saved by then.
 *
 * SQLite does this by itself: a transaction there takes the one write lock when it begins. PostgreSQL and MariaDB let both in, so something they
 * share is held first. When the thing exists already, its own row is held (`on`). When it is about to be made for the first time there is no row
 * yet, so the ledger's owner, the company or the person, is held instead (`in`).
 *
 * Two changes that wait for each other are told so by the database and one is made again from the start, so a change passed here only writes to the
 * database.
 */
final class Turns
{
    private const TRIES = 3;

    /**
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public static function in(LedgerContext $ledger, Closure $change): mixed
    {
        return DB::transaction(function () use ($ledger, $change) {
            $ledger->isCompany()
                ? Team::query()->whereKey($ledger->teamId)->lockForUpdate()->value('id')
                : User::query()->whereKey($ledger->userId)->lockForUpdate()->value('id');

            return $change();
        }, self::TRIES);
    }

    /**
     * The model is brought up to date with what is saved.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public static function on(Model $thing, Closure $change): mixed
    {
        return DB::transaction(function () use ($thing, $change) {
            $now = $thing->newQueryWithoutScopes()->whereKey($thing->getKey())->lockForUpdate()->firstOrFail();
            $thing->setRawAttributes($now->getAttributes(), true);

            return $change();
        }, self::TRIES);
    }
}
