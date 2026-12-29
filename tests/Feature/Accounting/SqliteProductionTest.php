<?php

namespace Tests\Feature\Accounting;

use App\Models\Transaction;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\GuardsTheBooksInTheDatabase;
use Tests\TestCase;

/**
 * EA-2 (M-04, P-02): what production (SQLite) gets from the database itself. Runs on a real SQLite file with real commits
 * and real worker processes, because an in-memory database in one transaction cannot show a lock or a commit-time check.
 * (The PostgreSQL equivalents are ConcurrencyTest and JournalPosterTest.)
 */
class SqliteProductionTest extends TestCase
{
    use GuardsTheBooksInTheDatabase;

    private const UNBALANCED = 'FOREIGN KEY constraint failed';

    private static ?string $template = null;

    private string $file;

    private string $original;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite only.');
        }

        $this->original = (string) config('database.connections.sqlite.database');

        if (self::$template === null) {
            self::$template = storage_path('framework/testing/ea2-template-'.getmypid().'.sqlite');
            @mkdir(dirname(self::$template), 0775, true);
            @unlink(self::$template);
            touch(self::$template);
            $this->point(self::$template);
            Artisan::call('migrate', ['--force' => true]);
            DB::select('pragma wal_checkpoint(TRUNCATE)');
            $this->point($this->original);
        }

        $this->file = storage_path('framework/testing/ea2-'.getmypid().'-'.bin2hex(random_bytes(4)).'.sqlite');
        copy(self::$template, $this->file);
        $this->point($this->file);
    }

    protected function tearDown(): void
    {
        if (isset($this->original)) {
            $this->point($this->original);
        }
        foreach (['', '-wal', '-shm'] as $suffix) {
            if (isset($this->file)) {
                @unlink($this->file.$suffix);
            }
        }
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$template !== null) {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink(self::$template.$suffix);
            }
            self::$template = null;
        }
        parent::tearDownAfterClass();
    }

    private function point(string $database): void
    {
        config(['database.connections.sqlite.database' => $database]);
        DB::purge('sqlite');
    }

    // ── settings ───────────────────────────────────────────────────────────

    public function test_the_connection_is_tuned_for_a_single_file_with_several_writers(): void
    {
        $this->assertSame('wal', strtolower((string) DB::selectOne('pragma journal_mode')->journal_mode));
        $this->assertSame(15000, (int) DB::selectOne('pragma busy_timeout')->timeout);
        $this->assertSame(1, (int) DB::selectOne('pragma synchronous')->synchronous, 'NORMAL');
        $this->assertSame('IMMEDIATE', config('database.connections.sqlite.transaction_mode'));
    }

    private function childEnv(): array
    {
        return ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->file, 'DB_URL' => ''];
    }
}
