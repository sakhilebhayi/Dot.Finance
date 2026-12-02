<?php

namespace Tests\Feature\Bank;

use App\Console\Commands\DemoSeed;
use App\Models\Bank\BankReconciliation;
use App\Models\Bank\BankStatementLine;
use App\Models\Team;
use App\Models\User;
use App\Services\Bank\ExceptionClassifier;
use App\Services\Bank\MatchingService;
use App\Support\Ledger\LedgerContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BankDemoSeedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_the_demo_gets_a_reconciled_month_and_an_open_one_with_exceptions(): void
    {
        // The demo builds "this month, up to yesterday". On the 1st there is no such day yet, so there is no open month and the draft this test
        // looks for does not exist (EA-4, F-03: the test failed on the 1st of every month). Pin the clock to a mid-month day so it is the same
        // every day of the year; the 1st has its own test below.
        $this->travelTo(now()->startOfMonth()->addDays(14)->setTime(10, 0));

        $this->assertSame(0, Artisan::call('finance:demo-seed'));
        $this->assertSame(0, Artisan::call('finance:demo-seed-bank'), Artisan::output());

        $user = User::query()->where('email', DemoSeed::EMAIL)->firstOrFail();
        $context = LedgerContext::company(Team::query()->where('user_id', $user->id)->where('name', DemoSeed::COMPANY)->firstOrFail());

        LedgerContext::run($context, function () {
            $done = BankReconciliation::query()->where('status', 'completed')->get();
            $this->assertCount(1, $done);
            $this->assertSame(0, $done->first()->difference_cents);
            $this->assertGreaterThan(10, BankStatementLine::query()->whereNotNull('reconciliation_id')->count());

            $open = BankReconciliation::query()->where('status', 'draft')->firstOrFail();
            $suggest = app(MatchingService::class)->suggest($open);
            $this->assertNotEmpty($suggest['proposals']);

            $proposed = collect($suggest['proposals'])->pluck('line_ids')->flatten()->flip();
            $groups = collect(app(ExceptionClassifier::class)->classify($open, collect($suggest['lines'])->reject(fn ($l, $id) => $proposed->has($id))->values(), collect($suggest['entries'])))->pluck('key')->all();
            $this->assertContains('interest', $groups);
            $this->assertContains('money_in', $groups);
        });

        // running it again, or rebuilding the ledger around bank history, is refused rather than half-done
        $this->assertSame(1, Artisan::call('finance:demo-seed-bank'));
        $this->assertSame(1, Artisan::call('finance:demo-seed', ['--fresh' => true]));
        $this->assertStringContainsString('append-only', Artisan::output());
    }

    public function test_on_the_first_of_a_month_the_demo_has_only_the_reconciled_month_and_says_nothing_is_wrong(): void
    {
        $this->travelTo(now()->startOfMonth()->setTime(9, 0));

        $this->assertSame(0, Artisan::call('finance:demo-seed'));
        $this->assertSame(0, Artisan::call('finance:demo-seed-bank'), Artisan::output());

        $user = User::query()->where('email', DemoSeed::EMAIL)->firstOrFail();
        $context = LedgerContext::company(Team::query()->where('user_id', $user->id)->where('name', DemoSeed::COMPANY)->firstOrFail());

        LedgerContext::run($context, function () {
            $this->assertCount(1, BankReconciliation::query()->where('status', 'completed')->get(), 'last month is reconciled');
            $this->assertSame(0, BankReconciliation::query()->where('status', 'draft')->count(), 'nothing of this month has happened yet on the 1st');
        });
    }
}
