<?php

namespace Tests\Feature\Accounting;

use App\Models\Account;
use App\Models\Accounting\GlAccount;
use App\Models\Accounting\JournalEntry;
use App\Models\Licences\LicencePayment;
use App\Models\RecurringRule;
use App\Models\Tax\TaxProfile;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\GlVerifier;
use App\Services\Accounting\JournalHasher;
use App\Services\Accounting\Periods;
use App\Services\Licences\LicenceWebhookProcessor;
use App\Services\Tax\IncomeTaxEstimator;
use App\Services\TransactionRecurrenceService;
use App\Support\Ledger\LedgerContext;
use Carbon\CarbonImmutable;
use Database\Seeders\TaxModuleRulesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsAccounting;
use Tests\Concerns\BuildsLicences;
use Tests\Concerns\LiftsJournalGuards;
use Tests\TestCase;

/**
 * EA-1 regression tests (M-02, M-03, M-05, M-07, M-10, F-02). Each failed before its fix.
 */
class MoneyIntegrityEa1Test extends TestCase
{
    use BuildsAccounting, BuildsLicences, LiftsJournalGuards, RefreshDatabase;

    private User $user;

    private LedgerContext $ctx;

    private Account $bank;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->user = User::factory()->withPersonalTeam()->create();
        $this->ctx = LedgerContext::personal($this->user);
        $this->bank = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Cheque', 'opening_balance_cents' => 100_000, 'opening_balance_date' => '2026-01-01']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function store(array $o = [])
    {
        return $this->actingAs($this->user)->post(route('transactions.store'), array_merge([
            'account_id' => $this->bank->id, 'description' => 'Fuel', 'amount' => '250.00', 'type' => 'expense', 'date' => '2026-03-05',
        ], $o));
    }

    private function verify(): array
    {
        return LedgerContext::run($this->ctx, fn () => app(GlVerifier::class)->verify($this->ctx));
    }

    private function failing(): array
    {
        return collect($this->verify()['checks'])->where('ok', false)->pluck('code')->values()->all();
    }

    // ── M-02 ───────────────────────────────────────────────────────────────

    public function test_a_foreign_row_with_no_rate_is_refused_in_a_closed_month_and_deferred_in_an_open_one(): void
    {
        $this->enableAccounting($this->ctx);
        $usd = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Dollars', 'currency' => 'USD', 'opening_balance_cents' => 0, 'opening_balance_date' => '2026-01-01']);
        $this->store(['date' => '2026-03-05']);
        LedgerContext::run($this->ctx, fn () => app(Periods::class)->closeThrough($this->ctx, CarbonImmutable::parse('2026-02-28'), $this->user));

        $this->store(['account_id' => $usd->id, 'date' => '2026-02-20', 'description' => 'USD backdated'])->assertSessionHasErrors('date');
        $this->assertSame(0, Transaction::query()->forContext($this->ctx)->where('description', 'USD backdated')->count(), 'nothing was saved into the closed month');

        $this->store(['account_id' => $usd->id, 'date' => '2026-03-20', 'description' => 'USD open month'])->assertSessionDoesntHaveErrors();
        $this->assertSame(1, Transaction::query()->forContext($this->ctx)->where('description', 'USD open month')->count(), 'an open month still defers a missing rate');

        $this->assertSame([], array_values(array_diff($this->failing(), ['pending_sources', 'cash_tie_out'])), 'the closed month is untouched');
    }

    // ── M-03 / M-10 ────────────────────────────────────────────────────────

    private function postedEntry(): JournalEntry
    {
        $this->enableAccounting($this->ctx);
        $this->store(['date' => '2026-03-05', 'description' => 'Fuel for the van']);
        $this->store(['date' => '2026-03-06', 'description' => 'Tyres']);

        return LedgerContext::run($this->ctx, fn () => JournalEntry::query()->forContext($this->ctx)->where('source_type', 'transaction')->orderBy('entry_number')->firstOrFail());
    }

    public function test_new_entries_are_written_with_the_current_hash_version_and_verify_clean(): void
    {
        $entry = $this->postedEntry();

        $this->assertSame(JournalHasher::CURRENT, (int) $entry->hash_version);
        $this->assertTrue($this->verify()['ok'], json_encode($this->verify()['checks']));
    }

    public function test_a_line_moved_to_another_account_is_detected(): void
    {
        $entry = $this->postedEntry();
        $debit = DB::table('journal_lines')->where('journal_entry_id', $entry->id)->where('debit_cents', '>', 0)->first();
        $other = LedgerContext::run($this->ctx, fn () => GlAccount::query()->forContext($this->ctx)->where('class', 'expense')->where('is_postable', true)->where('id', '<>', $debit->gl_account_id)->firstOrFail());

        $this->liftJournalGuards();
        DB::table('journal_lines')->where('id', $debit->id)->update(['gl_account_id' => $other->id]);

        $this->assertContains('entry_numbers', $this->failing());
    }

    public function test_an_edited_memo_party_description_or_total_is_detected(): void
    {
        $entry = $this->postedEntry();
        $this->liftJournalGuards();

        foreach ([
            fn () => DB::table('journal_entries')->where('id', $entry->id)->update(['memo' => 'Something else']),
            fn () => DB::table('journal_lines')->where('journal_entry_id', $entry->id)->where('line_no', 1)->update(['description' => 'Edited']),
            fn () => DB::table('journal_lines')->where('journal_entry_id', $entry->id)->where('line_no', 1)->update(['party_id' => 987]),
            fn () => DB::table('journal_lines')->where('journal_entry_id', $entry->id)->where('line_no', 1)->update(['tax_code_id' => 987]),
        ] as $tamper) {
            DB::beginTransaction();
            $tamper();
            $this->assertContains('entry_numbers', $this->failing());
            DB::rollBack();
            $this->assertTrue($this->verify()['ok']);
        }
    }

    public function test_a_chain_written_before_hash_versions_still_verifies(): void
    {
        $this->postedEntry();
        $this->liftJournalGuards();

        // Rewrite the whole chain exactly as the poster did before versions existed (the original formula, written out
        // here independently of JournalHasher), and mark every entry version 1 as the migration does.
        $previous = null;
        foreach (DB::table('journal_entries')->orderBy('entry_number')->get() as $e) {
            $lines = DB::table('journal_lines')->where('journal_entry_id', $e->id)->orderBy('line_no')->get()->map(
                fn ($l) => implode(':', [$l->gl_account_id, $l->debit_cents, $l->credit_cents, $l->txn_currency, $l->txn_amount_cents, $l->fx_rate_e8, $l->cash_account_id, $l->category_id])
            )->implode(',');
            $hash = hash('sha256', implode('|', [$previous ?? '', $this->ctx->key(), $e->entry_number, substr($e->entry_date, 0, 10), $e->source_type, $e->source_id, $e->source_version, $e->currency, $lines]));
            DB::table('journal_entries')->where('id', $e->id)->update(['prev_hash' => $previous, 'entry_hash' => $hash, 'hash_version' => 1]);
            $previous = $hash;
        }

        $this->assertSame(1, (int) DB::table('journal_entries')->min('hash_version'));
        $this->assertTrue($this->verify()['ok'], json_encode($this->verify()['checks']));

        // and a version-1 entry is still checked against its own content
        DB::table('journal_lines')->where('journal_entry_id', DB::table('journal_entries')->min('id'))->where('line_no', 1)->update(['debit_cents' => DB::raw('debit_cents')]);
        DB::table('journal_entries')->orderBy('id')->limit(1)->update(['source_id' => 'tampered']);
        $this->assertContains('entry_numbers', $this->failing());
    }

    // ── M-05 ───────────────────────────────────────────────────────────────

    public function test_the_cash_ledger_income_tax_base_leaves_out_other_currencies(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-03-10 09:00'));
        $this->seed(TaxModuleRulesSeeder::class);
        $zar = $this->bank;
        $usd = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Dollars', 'currency' => 'USD', 'opening_balance_cents' => 0, 'opening_balance_date' => '2026-01-01']);
        Transaction::factory()->create(['account_id' => $zar->id, 'type' => 'income', 'amount_cents' => 1_000_000, 'currency' => 'ZAR', 'date' => '2026-06-01']);
        Transaction::factory()->create(['account_id' => $usd->id, 'type' => 'income', 'amount_cents' => 5_000_000, 'currency' => 'USD', 'date' => '2026-06-02']);
        Transaction::factory()->create(['account_id' => $zar->id, 'type' => 'expense', 'amount_cents' => 200_000, 'currency' => 'ZAR', 'date' => '2026-06-03']);
        $profile = TaxProfile::query()->create($this->ctx->ownerAttributes() + ['jurisdiction' => 'ZA', 'legal_entity' => 'sole_proprietor', 'tax_regime' => 'standard', 'financial_year_end_month' => 2]);

        $e = LedgerContext::run($this->ctx, fn () => app(IncomeTaxEstimator::class)->estimate($this->ctx, $profile, CarbonImmutable::parse('2027-02-28'), CarbonImmutable::today()));

        $this->assertSame(1_000_000, $e->incomeCents, 'USD cents are not added to rand cents');
        $this->assertSame(200_000, $e->expenseCents);
        $this->assertTrue(collect($e->warnings)->contains(fn ($w) => str_contains($w, 'other than ZAR')));
    }

    // ── M-07 ───────────────────────────────────────────────────────────────

    public function test_a_redelivered_earlier_partial_refund_is_not_applied_again(): void
    {
        $this->setUpLicences();
        [, $ref] = $this->checkedOut();
        $this->paystack->pay($ref, ['plan_code' => 'PLN_fake1'], 29700);
        $processor = app(LicenceWebhookProcessor::class);
        $processor->handle('charge.success', $this->chargeSuccess($ref)['data']);

        $refund = fn (int $id, int $amount) => ['id' => $id, 'transaction_reference' => $ref, 'amount' => $amount, 'status' => 'processed'];
        $processor->handle('refund.processed', $refund(1001, 5_000));
        $processor->handle('refund.processed', $refund(1002, 4_000));
        $processor->handle('refund.processed', $refund(1001, 5_000)); // Paystack redelivers the first
        $processor->handle('refund.processed', $refund(1002, 4_000));

        $payment = LicencePayment::query()->firstOrFail();
        $this->assertSame(9_000, $payment->refunded_minor);
        $this->assertSame('partially_refunded', $payment->status);
        $this->assertEqualsCanonicalizing(['1001', '1002'], $payment->refund_ids);
    }

    // ── F-02 ───────────────────────────────────────────────────────────────

    public function test_a_blocked_occurrence_does_not_roll_back_later_ones_and_is_retried(): void
    {
        Carbon::setTestNow('2026-05-20');
        $this->enableAccounting($this->ctx);
        $this->store(['date' => '2026-03-05']);
        // 15 Feb is closed; the rule owes Feb (closed), Mar, Apr and May.
        $rule = RecurringRule::factory()->create(['user_id' => $this->user->id, 'account_id' => $this->bank->id, 'description' => 'Rent', 'amount_cents' => 50_000, 'type' => 'expense', 'start_date' => '2026-02-15', 'next_occurrence_date' => '2026-02-15', 'recurrence_type' => 'monthly', 'recurrence_interval' => 1]);
        LedgerContext::run($this->ctx, fn () => app(Periods::class)->closeThrough($this->ctx, CarbonImmutable::parse('2026-02-28'), $this->user));

        $created = app(TransactionRecurrenceService::class)->generateDueOccurrences();

        $this->assertSame(3, $created, 'March, April and May are written');
        $this->assertSame(['2026-03-15', '2026-04-15', '2026-05-15'], Transaction::query()->forContext($this->ctx)->where('recurring_rule_id', $rule->id)->orderBy('date')->get()->map(fn ($t) => $t->date->toDateString())->all());
        $this->assertSame('2026-02-15', $rule->refresh()->next_occurrence_date->toDateString(), 'the blocked date stays on the rule, so it is retried and visible');
        $this->assertNull($rule->ended_at);

        $this->assertSame(0, app(TransactionRecurrenceService::class)->generateDueOccurrences(), 'a second run writes nothing twice');
        $this->assertSame(3, Transaction::query()->forContext($this->ctx)->where('recurring_rule_id', $rule->id)->count());
        $this->assertTrue($this->verify()['ok'], json_encode($this->verify()['checks']));
    }
}
