<?php

namespace Tests\Feature\Ops;

use App\Support\Database\MariaDbDump;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** On MariaDB a backup is only called one when the dump tool finished and every table is in the copy. The restore is in mariadb.yml. */
class BackupMariaDbTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/finance-dump-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/backups', 0750, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_merge(glob($this->dir.'/backups/*') ?: [], glob($this->dir.'/*.*') ?: []));
        rmdir($this->dir.'/backups');
        rmdir($this->dir);
        parent::tearDown();
    }

    private function copyOf(string $sql): string
    {
        file_put_contents($file = $this->dir.'/copy.sql.gz', gzencode($sql));

        return $file;
    }

    /** A stand-in for the dump tool, so that its command line and its failures can be tested without a MariaDB. */
    private function tool(string $body): string
    {
        file_put_contents($file = $this->dir.'/tool.sh', "#!/bin/sh\n".$body."\n");
        chmod($file, 0700);

        return $file;
    }

    public function test_a_copy_that_stops_early_or_lacks_a_table_is_not_a_backup(): void
    {
        $table = "CREATE TABLE `users` (\n  `id` int\n);\n";
        $end = "-- Dump completed on 2026-12-28 10:00:00\n";

        $this->assertNull(MariaDbDump::problem($this->copyOf($table.$end), ['users']));
        $this->assertSame('it stops before the end', MariaDbDump::problem($this->copyOf($table), ['users']));
        $this->assertSame('it lacks billing_audit', MariaDbDump::problem($this->copyOf($table.$end), ['users', 'billing_audit']));
        $this->assertSame('it stops before the end', MariaDbDump::problem($this->copyOf(''), []));

        $whole = (string) file_get_contents($this->copyOf(random_bytes(20000)."\n".$table.$end));
        file_put_contents($this->dir.'/copy.sql.gz', substr($whole, 0, 9000));
        $this->assertSame('it stops before the end', MariaDbDump::problem($this->dir.'/copy.sql.gz', ['users']));
    }

    public function test_the_password_is_never_on_the_command_line_and_its_file_is_private_and_removed(): void
    {
        $tool = $this->tool('echo "args: $*"; f="${1#--defaults-extra-file=}"; ls -l "$f" | cut -c1-10; cat "$f"');

        MariaDbDump::write(['host' => 'db.test', 'port' => 3306, 'username' => 'finance', 'password' => 'a "b\\c#d', 'database' => 'finance'], $this->dir.'/out.gz', $tool);

        $seen = (string) gzdecode((string) file_get_contents($this->dir.'/out.gz'));
        $arguments = explode("\n", $seen)[0];
        $this->assertStringNotContainsString('a "b', $arguments);
        $this->assertStringContainsString('--single-transaction', $arguments);
        $this->assertStringContainsString('-rw-------', $seen);
        $this->assertStringContainsString('password="a \\"b\\\\c#d"', $seen);
        $this->assertFileDoesNotExist($this->dir.'/out.gz.cnf');
        $this->assertSame(0600, fileperms($this->dir.'/out.gz') & 0777);
    }

    public function test_a_tool_that_fails_is_a_failure(): void
    {
        $tool = $this->tool('echo "access denied" >&2; exit 2');

        $this->expectExceptionMessage('the dump tool stopped with code 2: access denied');
        MariaDbDump::write(['database' => 'finance'], $this->dir.'/out.gz', $tool);
    }

    public function test_the_command_copies_mariadb_and_says_so_when_it_did_not(): void
    {
        $file = $this->dir.'/backups/before.sql.gz';

        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->artisan('finance:ops:backup-mariadb', ['file' => $file])->expectsOutputToContain('nothing was backed up')->assertFailed();
            $this->assertFileDoesNotExist($file);

            return;
        }

        $this->artisan('finance:ops:backup-mariadb', ['file' => $file])->expectsOutputToContain('read back to the end')->assertSuccessful();
        $this->assertStringContainsString('CREATE TABLE `journal_entries`', (string) gzdecode((string) file_get_contents($file)));
        $this->artisan('finance:ops:backup-mariadb', ['file' => $file])->expectsOutputToContain('already there')->assertFailed();
    }

    /** The deploy decides by the .env whether to copy: however the word is quoted, and never for SQLite. */
    public function test_the_deploy_knows_mariadb_in_every_way_the_env_file_can_say_it(): void
    {
        $deploy = (string) file_get_contents(base_path('.github/workflows/deploy.yml'));
        $this->assertSame(2, preg_match_all('/^ +sqlite_copy\n +mariadb_copy$/m', $deploy), 'both ways into maintenance mode take a copy');
        $this->assertSame(1, preg_match('/^ +(grep -qE .+\(mysql\|mariadb\).+) \.env \|\| return 0$/m', $deploy, $line));

        foreach (['mysql' => 0, '"mysql"' => 0, "'mysql'" => 0, 'mariadb' => 0, 'sqlite' => 1, 'mysqlite' => 1, 'pgsql' => 1] as $word => $answer) {
            file_put_contents($this->dir.'/some.env', "APP_ENV=production\nDB_CONNECTION={$word}\n");
            exec($line[1].' '.escapeshellarg($this->dir.'/some.env'), $ignored, $code);
            $this->assertSame($answer, $code, $word);
        }
    }
}
