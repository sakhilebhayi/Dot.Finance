<?php

namespace App\Console\Commands\Ops;

use App\Support\Database\MariaDbDump;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * One copy of the MariaDB database, made before a release (deploy.yml) and read back to the end before it counts. It only reads the database.
 * The nightly sets are scripts/ops/backup.sh; on SQLite the release copies the file itself.
 */
#[Signature('finance:ops:backup-mariadb {file : Where to write the copy (.sql.gz); it must not exist yet}')]
#[Description('Copy the MariaDB database to a file and read the copy back')]
class BackupMariaDb extends Command
{
    public function handle(): int
    {
        $file = (string) $this->argument('file');

        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->error('This copies a MariaDB database, and the application is not on one: nothing was backed up.');

            return self::FAILURE;
        }
        if (file_exists($file)) {
            $this->error("{$file} is already there: nothing was backed up.");

            return self::FAILURE;
        }

        $partial = $file.'.partial';
        try {
            $tables = array_column(Schema::getTables(DB::getDatabaseName()), 'name');
            MariaDbDump::write((array) DB::connection()->getConfig(), $partial);
            $problem = $tables === [] ? 'the database has no tables' : MariaDbDump::problem($partial, $tables);
        } catch (Throwable $e) {
            $problem = $e->getMessage();
        }

        if ($problem !== null) {
            @unlink($partial);
            $this->error("The database was not backed up: {$problem}");

            return self::FAILURE;
        }

        rename($partial, $file);
        $this->info("{$file}: ".count($tables).' tables, read back to the end');

        return self::SUCCESS;
    }
}
