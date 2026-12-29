<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;

/**
 * Unique rules that hold for some rows only ("one draft per account"), or that treat a missing value as a value ("no owner" is one owner).
 *
 * SQLite and PostgreSQL say that in the index. MariaDB cannot, so there the index reads hidden columns the database fills by itself: a value that is
 * empty where the rule does not apply (rows with an empty value never clash), or a stand-in for the missing value. Nothing writes to them, and
 * `select *` does not show them.
 */
final class Uniques
{
    /** One number for the ledger a row belongs to: a person, a company (below zero) or nobody. */
    public const OWNER = ['owner_key', 'bigint', 'case when user_id is not null then cast(user_id as signed) when team_id is not null then -cast(team_id as signed) else 0 end'];

    /**
     * @param  string  $columns  the columns of the index as SQLite and PostgreSQL write them
     * @param  string|null  $where  the rows the rule applies to, on SQLite and PostgreSQL
     * @param  list<string|array{0: string, 1: string, 2: string}>  $onMariaDb  a column, or a hidden one: its name, type and expression
     */
    public static function add(string $table, string $name, string $columns, ?string $where, array $onMariaDb): void
    {
        if (! Guards::onMariaDb()) {
            DB::statement("CREATE UNIQUE INDEX {$name} ON {$table} ({$columns})".($where !== null ? " WHERE {$where}" : ''));

            return;
        }

        $parts = [];
        $keys = [];
        foreach ($onMariaDb as $column) {
            if (is_array($column)) {
                [$hidden, $type, $expression] = $column;
                $parts[] = "ADD COLUMN `{$hidden}` {$type} GENERATED ALWAYS AS ({$expression}) VIRTUAL INVISIBLE";
                $column = $hidden;
            }
            $keys[] = "`{$column}`";
        }
        $parts[] = "ADD UNIQUE INDEX `{$name}` (".implode(', ', $keys).')';
        DB::statement("ALTER TABLE `{$table}` ".implode(', ', $parts));
    }

    /** @param list<string> $hidden the hidden columns that came with the index on MariaDB */
    public static function drop(string $table, string $name, array $hidden): void
    {
        if (! Guards::onMariaDb()) {
            DB::statement("DROP INDEX IF EXISTS {$name}");

            return;
        }

        DB::statement("ALTER TABLE `{$table}` DROP INDEX IF EXISTS `{$name}`".implode('', array_map(fn (string $c) => ", DROP COLUMN IF EXISTS `{$c}`", $hidden)));
    }

    /** MariaDB allows 64 letters in a name. The usual, longer name stays where it is allowed. */
    public static function shortName(string $name): ?string
    {
        return Guards::onMariaDb() ? $name : null;
    }
}
