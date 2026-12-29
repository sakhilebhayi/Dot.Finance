<?php

namespace App\Support\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * For the undo of a migration. MariaDB insists on an index for every foreign key: it makes one itself, takes it away once a migration adds an index that
 * starts with the same column, and then refuses to let that one go. This puts its own index back first.
 */
final class ForeignIndex
{
    public static function keep(string $table, string $column): void
    {
        $name = "{$table}_{$column}_foreign";

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && ! Schema::hasIndex($table, $name)) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($column, $name));
        }
    }
}
