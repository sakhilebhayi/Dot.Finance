<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;

/**
 * A MariaDB database of its own for the tests that really save: several processes at once, or a rule that is only checked at the end. It is made
 * once for each run of the suite, emptied before each test that uses it, and dropped at the end. The suite's own database is not touched.
 */
final class OwnMariaDb
{
    private static ?string $name = null;

    /** @var list<string> tables that a migration fills, left as they are */
    private static array $filled = [];

    /**
     * Points this test at the empty database.
     *
     * @return array<string, string> what a child process needs to reach the same database
     */
    public static function start(): array
    {
        $new = self::$name === null;
        self::$name ??= 'finance_own_'.getmypid();

        if ($new) {
            DB::statement('CREATE DATABASE '.self::$name);
            $server = config('database.connections.mysql');
            register_shutdown_function(function () use ($server): void {
                (new PDO("mysql:host={$server['host']};port={$server['port']}", $server['username'], $server['password']))->exec('DROP DATABASE IF EXISTS '.self::$name);
            });
        }

        config(['database.connections.mysql.database' => self::$name]);
        DB::purge('mysql');

        if ($new) {
            Artisan::call('migrate', ['--force' => true]);
            self::$filled = array_values(array_filter(self::tables(), fn (string $table): bool => DB::table($table)->exists()));
        } else {
            DB::statement('SET foreign_key_checks = 0');
            foreach (array_diff(self::tables(), self::$filled) as $table) {
                DB::statement("TRUNCATE TABLE `{$table}`");
            }
            DB::statement('SET foreign_key_checks = 1');
        }

        return ['DB_CONNECTION' => 'mysql', 'DB_DATABASE' => self::$name, 'DB_URL' => ''];
    }

    /** @return list<string> */
    private static function tables(): array
    {
        return array_map(fn (object $row): string => $row->name, DB::select("SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"));
    }
}
