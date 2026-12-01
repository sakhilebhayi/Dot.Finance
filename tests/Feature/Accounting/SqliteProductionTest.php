<?php

namespace Tests\Feature\Accounting;

use App\Models\Account;
use App\Models\Accounting\JournalEntry;
use App\Models\RecurringRule;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\GlVerifier;
use App\Services\Accounting\JournalPoster;
use App\Services\Accounting\PostingLine;
use App\Services\Accounting\PostingRequest;
use App\Support\Ledger\LedgerContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsAccounting;
use Tests\TestCase;

/**
 * EA-2 (M-04, P-02): what production (SQLite) gets from the database itself. Runs on a real SQLite file with real commits
 * and real worker processes, because an in-memory database in one transaction cannot show a lock or a commit-time check.
 * (The PostgreSQL equivalents are ConcurrencyTest and JournalPosterTest.)
 */
class SqliteProductionTest extends TestCase
{
    use BuildsAccounting;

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

    // ── guards ─────────────────────────────────────────────────────────────

    private function rawEntry(int $number, int $total = 100): array
    {
        $user = User::factory()->create();
        $ctx = LedgerContext::personal($user);
        $this->enableAccounting($ctx);
        $period = (int) (DB::table('accounting_periods')->where('user_id', $user->id)->value('id')
            ?? DB::table('accounting_periods')->insertGetId(['user_id' => $user->id, 'fiscal_year' => 2026, 'start_date' => '2026-03-01', 'end_date' => '2026-03-31', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]));
        $cash = (int) DB::table('gl_accounts')->where('user_id', $user->id)->value('id');

        $entry = fn (int $n) => DB::table('journal_entries')->insertGetId([
            'user_id' => $user->id, 'entry_number' => $n, 'entry_date' => '2026-03-12', 'period_id' => $period, 'status' => 'posted',
            'source_type' => 'manual', 'source_id' => "raw-{$n}", 'source_version' => 1, 'memo' => 'raw', 'currency' => 'ZAR', 'total_cents' => $total,
            'posted_at' => now(), 'entry_hash' => str_repeat('a', 64),
        ]);
        $line = fn (int $entryId, int $no, int $d, int $c) => DB::table('journal_lines')->insert([
            'user_id' => $user->id, 'journal_entry_id' => $entryId, 'line_no' => $no, 'entry_date' => '2026-03-12',
            'gl_account_id' => $cash, 'debit_cents' => $d, 'credit_cents' => $c, 'created_at' => now(),
        ]);

        return [$entry, $line, $number];
    }

    public function test_an_entry_that_does_not_balance_cannot_be_committed(): void
    {
        [$entry, $line, $n] = $this->rawEntry(900);
        $before = DB::table('journal_entries')->count();

        try {
            DB::transaction(function () use ($entry, $line, $n) {
                $id = $entry($n);
                $line($id, 1, 100, 0);
                $line($id, 2, 0, 90);
            });
            $this->fail('the unbalanced entry was committed');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('FOREIGN KEY constraint failed', $e->getMessage());
        }

        $this->assertSame($before, DB::table('journal_entries')->count(), 'nothing was left behind');
        $this->assertFalse(DB::connection()->getPdo()->inTransaction(), 'the failed commit left no transaction open on the connection');
    }

    public function test_an_entry_with_one_line_or_none_cannot_be_committed(): void
    {
        [$entry, $line, $n] = $this->rawEntry(901);

        foreach ([0, 1] as $lines) {
            try {
                DB::transaction(function () use ($entry, $line, $n, $lines) {
                    $id = $entry($n + $lines);
                    if ($lines === 1) {
                        $line($id, 1, 100, 0);
                    }
                });
                $this->fail("an entry with {$lines} line(s) was committed");
            } catch (\PDOException $e) {
                $this->assertStringContainsString('FOREIGN KEY constraint failed', $e->getMessage());
            }
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        }
        $this->assertSame(0, DB::table('journal_entries')->where('source_id', 'like', 'raw-%')->count());
    }

    public function test_lines_that_balance_but_not_to_the_entry_total_cannot_be_committed(): void
    {
        [$entry, $line, $n] = $this->rawEntry(902, total: 100);

        try {
            DB::transaction(function () use ($entry, $line, $n) {
                $id = $entry($n);
                $line($id, 1, 90, 0);
                $line($id, 2, 0, 90);
            });
            $this->fail('lines that do not add up to the entry total were committed');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('FOREIGN KEY constraint failed', $e->getMessage());
        }
    }

    public function test_a_balanced_entry_commits(): void
    {
        [$entry, $line, $n] = $this->rawEntry(903);

        DB::transaction(function () use ($entry, $line, $n) {
            $id = $entry($n);
            $line($id, 1, 100, 0);
            $line($id, 2, 0, 40);
            $line($id, 3, 0, 60);
        });

        $this->assertSame(1, DB::table('journal_entries')->where('source_id', "raw-{$n}")->count());
        $this->assertSame(1, (int) DB::table('journal_balance_gate')->where('entry_id', DB::table('journal_entries')->where('source_id', "raw-{$n}")->value('id'))->value('ok'));
    }

    public function test_a_line_cannot_be_added_to_a_posted_entry(): void
    {
        [$entry, $line, $n] = $this->rawEntry(904);
        $id = DB::transaction(function () use ($entry, $line, $n) {
            $id = $entry($n);
            $line($id, 1, 100, 0);
            $line($id, 2, 0, 100);

            return $id;
        });

        foreach ([[3, 5, 0], [3, 0, 5]] as [$no, $d, $c]) {
            try {
                DB::transaction(fn () => $line($id, $no, $d, $c));
                $this->fail('a line was added to a posted entry');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
        $this->assertSame(2, DB::table('journal_lines')->where('journal_entry_id', $id)->count());
    }

    public function test_the_poster_still_posts_and_reverses_with_the_guards_on(): void
    {
        $user = User::factory()->create();
        $ctx = LedgerContext::personal($user);
        $this->enableAccounting($ctx);

        $poster = app(JournalPoster::class);
        $entry = LedgerContext::run($ctx, function () use ($poster) {
            $posted = $poster->post(new PostingRequest(CarbonImmutable::parse('2026-03-10'), 'manual', 'guards', 1, 'Guards', [
                new PostingLine('cash', debitCents: 250),
                new PostingLine('sales', creditCents: 100),
                new PostingLine('other_income', creditCents: 150),
            ]));
            $poster->reverse($posted, 'test');

            return $posted;
        });

        $failing = collect(LedgerContext::run($ctx, fn () => app(GlVerifier::class)->verify($ctx))['checks'])->where('ok', false)->pluck('code')->all();
        $this->assertSame([], $failing);
        $this->assertSame(2, JournalEntry::withoutGlobalScopes()->where('user_id', $user->id)->count());
    }

    // ── concurrency ────────────────────────────────────────────────────────

    /**
     * @param  list<list<string>>  $commands
     * @return list<string>
     */
    private function runTogether(array $commands, array $env = []): array
    {
        $env = array_merge(getenv(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->file, 'DB_URL' => '',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'BROADCAST_CONNECTION' => 'null',
        ], $env);

        $startAt = microtime(true) + 2.0;
        $processes = [];
        foreach ($commands as $i => $args) {
            $cmd = array_merge([PHP_BINARY, base_path('tests/Support/concurrent_worker.php')], $args, [(string) $startAt]);
            $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            $this->assertIsResource($process);
            $processes[$i] = [$process, $pipes];
        }

        $results = [];
        foreach ($processes as $i => [$process, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            $code = proc_close($process);
            $this->assertSame(0, $code, "worker {$i} failed: ".mb_substr($err.$out, 0, 600));
            $this->assertStringNotContainsString('database is locked', $err.$out);
            $results[$i] = trim($out);
        }

        return $results;
    }

    public function test_parallel_postings_wait_for_each_other_and_all_succeed(): void
    {
        $user = User::factory()->create();
        $ctx = LedgerContext::personal($user);
        $this->enableAccounting($ctx);
        DB::select('pragma wal_checkpoint(PASSIVE)');

        $workers = 4;
        $each = 12;
        $this->runTogether(array_map(fn ($w) => ['post', (string) $user->id, (string) $w, (string) $each], range(1, $workers)));

        $numbers = JournalEntry::withoutGlobalScopes()->where('user_id', $user->id)->orderBy('entry_number')->pluck('entry_number')->all();
        $expected = $workers * $each + $each; // each worker's own keys, plus one entry per shared key whoever got there first

        $this->assertCount($expected, $numbers);
        $this->assertSame(range(1, $expected), $numbers, 'numbers are 1..N with no gap and no duplicate');
        $this->assertSame($each, JournalEntry::withoutGlobalScopes()->where('user_id', $user->id)->where('source_id', 'like', 'shared-%')->count());

        $report = LedgerContext::run($ctx, fn () => app(GlVerifier::class)->verify($ctx));
        $this->assertTrue($report['ok'], json_encode(collect($report['checks'])->where('ok', false)->values()));
    }

    public function test_two_schedulers_running_at_once_generate_each_occurrence_exactly_once(): void
    {
        $user = User::factory()->create();
        $ctx = LedgerContext::personal($user);
        $account = Account::factory()->create(['user_id' => $user->id, 'opening_balance_cents' => 100_000, 'opening_balance_date' => '2025-01-01']);
        $this->enableAccounting($ctx);
        $rule = RecurringRule::factory()->create([
            'user_id' => $user->id, 'account_id' => $account->id, 'amount_cents' => 1_000, 'type' => 'expense', 'recurrence_type' => 'daily', 'recurrence_interval' => 1,
            'start_date' => now()->subDays(11)->toDateString(), 'next_occurrence_date' => now()->subDays(11)->toDateString(),
        ]);

        $out = $this->runTogether([['catchup', (string) $user->id, (string) $rule->id], ['catchup', (string) $user->id, (string) $rule->id], ['catchup', (string) $user->id, (string) $rule->id]]);

        $this->assertSame(12, array_sum(array_map('intval', $out)), 'twelve days are due; however many runners race, twelve rows are written: '.json_encode($out));
        $this->assertSame(12, Transaction::withoutGlobalScopes()->where('recurring_rule_id', $rule->id)->count());
        $this->assertSame(12, JournalEntry::withoutGlobalScopes()->where('user_id', $user->id)->where('source_type', 'transaction')->count());
    }
}
