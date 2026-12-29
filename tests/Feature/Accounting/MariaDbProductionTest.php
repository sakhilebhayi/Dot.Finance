<?php

namespace Tests\Feature\Accounting;

use App\Models\Account;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\GuardsTheBooksInTheDatabase;
use Tests\Support\OwnMariaDb;
use Tests\TestCase;

/** What MariaDB must refuse by itself, with real saves and real worker processes. The same rules on today's database: SqliteProductionTest. */
class MariaDbProductionTest extends TestCase
{
    use GuardsTheBooksInTheDatabase;

    private const UNBALANCED = 'does not balance';

    /** @var array<string, string> */
    private array $env = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('MariaDB only.');
        }

        $this->env = OwnMariaDb::start();
    }

    private function childEnv(): array
    {
        return $this->env;
    }

    private function refused(callable $change, string $words): void
    {
        try {
            $change();
        } catch (QueryException $e) {
            $this->assertStringContainsString($words, $e->getMessage());

            return;
        }
        $this->fail("This should have been refused: {$words}");
    }

    public function test_the_connection_does_not_depend_on_the_servers_own_settings(): void
    {
        $settings = DB::selectOne('SELECT @@session.time_zone AS zone, @@session.sql_mode AS mode, @@session.transaction_isolation AS isolation, @@collation_connection AS letters');

        $this->assertSame('+00:00', $settings->zone);
        $this->assertSame('READ-COMMITTED', $settings->isolation);
        $this->assertSame('utf8mb4_unicode_ci', $settings->letters);
        foreach (['STRICT_TRANS_TABLES', 'ONLY_FULL_GROUP_BY', 'NO_ZERO_DATE'] as $mode) {
            $this->assertStringContainsString($mode, $settings->mode);
        }
    }

    public function test_an_entry_outside_a_transaction_is_refused_because_nobody_would_check_its_balance(): void
    {
        [$entry, , $n] = $this->rawEntry(905);

        $this->refused(fn () => $entry($n), 'transaction');
        $this->assertSame(0, DB::table('journal_entries')->where('source_id', "raw-{$n}")->count());
    }

    public function test_the_books_cannot_be_changed_or_thinned_out(): void
    {
        [$entry, $line, $n] = $this->rawEntry(906);
        $id = DB::transaction(function () use ($entry, $line, $n) {
            $id = $entry($n);
            $line($id, 1, 100, 0);
            $line($id, 2, 0, 100);

            return $id;
        });

        $this->refused(fn () => DB::table('journal_lines')->where('journal_entry_id', $id)->update(['debit_cents' => 1]), 'append-only');
        $this->refused(fn () => DB::table('journal_lines')->where('journal_entry_id', $id)->delete(), 'append-only');
        $this->refused(fn () => DB::table('journal_entries')->where('id', $id)->delete(), 'append-only');
        // MariaDB does not ask the rules of the rows it removes along with a person: the person's own rule asks them.
        $this->refused(fn () => DB::table('users')->where('id', DB::table('journal_entries')->where('id', $id)->value('user_id'))->delete(), 'append-only');
        $this->assertSame(2, DB::table('journal_lines')->where('journal_entry_id', $id)->count());
    }

    public function test_codes_differ_by_every_letter_and_names_are_found_whatever_the_case(): void
    {
        $user = User::factory()->create();
        Account::factory()->create(['user_id' => $user->id, 'name' => 'Café Savings', 'opening_balance_cents' => 0]);

        $this->assertSame(1, DB::table('accounts')->where('name', 'like', '%café savings%')->count());
        $this->assertSame('utf8mb4_bin', DB::selectOne("SELECT collation_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'journal_entries' AND column_name = 'source_id'")->name);
    }
}
