<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Enums\FinanceRole;
use App\Models\Account;
use App\Models\Accounting\GlAccount;
use App\Models\Planning\PlanBudget;
use App\Models\Tax\TaxReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Controls\SpendLimits;
use App\Services\Planning\PlanBudgets;
use App\Services\Tax\DeadlineGenerator;
use App\Services\Tax\Exceptions\TaxException;
use App\Services\Tax\TaxReturnService;
use App\Services\TransferService;
use App\Support\Ledger\LedgerContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsTaxFixtures;
use Tests\TestCase;
use Throwable;

/**
 * Two people have the same page open and both press a button: the second one's page shows what was true a moment ago.
 * tests/Fixtures/finance-race.php does the same, and much more, with six real processes.
 */
class SameMomentTest extends TestCase
{
    use BuildsTaxFixtures;
    use RefreshDatabase;

    /** @param class-string<Throwable> $how */
    private function refused(string $how, callable $second): void
    {
        try {
            $second();
        } catch (Throwable $e) {
            $this->assertInstanceOf($how, $e, $e->getMessage());

            return;
        }
        $this->fail('The second one was not told that it had already changed.');
    }

    public function test_money_is_not_recorded_in_an_account_deleted_a_moment_ago(): void
    {
        $me = $this->user();
        [$from, $to] = [Account::factory()->create(['user_id' => $me->id, 'currency' => 'ZAR']), Account::factory()->create(['user_id' => $me->id, 'currency' => 'ZAR'])];
        $page = $to->fresh();
        $to->delete();

        $this->refused(ValidationException::class, fn () => app(TransferService::class)->create($me, $from, $page, 500, null, now(), 'Move', null));

        $this->assertSame(0, Transaction::query()->withoutGlobalScopes()->where('account_id', $page->id)->count());
    }

    public function test_one_new_person_signing_in_twice_gets_one_account(): void
    {
        [$uuid, $signIn] = [(string) Str::uuid(), app(ProvisionUserFromInfoDot::class)];

        $first = $signIn->create('new@example.test', 'New Person', $uuid);
        $second = $signIn->create('new@example.test', 'New Person', $uuid);

        $this->assertTrue($first->is($second));
        $this->assertSame(1, User::query()->where('infodot_user_uuid', $uuid)->count());
    }

    public function test_a_plan_that_was_sent_in_is_not_changed_from_a_page_opened_before(): void
    {
        $ctx = $this->taxLedger();
        $plans = app(PlanBudgets::class);
        LedgerContext::run($ctx, function () use ($ctx, $plans): void {
            $gl = GlAccount::query()->where('class', 'expense')->firstOrFail()->id;
            $first = $plans->create($ctx, $this->people['owner'], ['name' => 'Plan', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'currency' => 'ZAR']);
            $plans->setLines($first, [['gl_account_id' => $gl, 'annual' => 1_200]]);
            $page = PlanBudget::query()->findOrFail($first->id);
            $plans->submit($first, $this->people['owner']);

            $this->refused(Throwable::class, fn () => $plans->setLines($page, [['gl_account_id' => $gl, 'annual' => 999_999]]));
            $this->assertSame(1_200, (int) DB::table('plan_budget_lines')->where('plan_budget_id', $first->id)->sum('amount_cents'));
        });
    }

    public function test_a_limit_set_by_two_people_is_one_limit(): void
    {
        $ctx = $this->taxLedger();
        foreach ([100_000, 200_000] as $cents) {
            app(SpendLimits::class)->set($this->people['owner'], $ctx, null, FinanceRole::Bookkeeper, 'ZAR', 'monthly', $cents);
        }

        $this->assertSame([200_000], DB::table('spend_limits')->pluck('limit_cents')->map(intval(...))->all());
    }

    public function test_a_vat_return_is_started_corrected_settled_and_revised_once(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00'));
        $ctx = $this->taxLedger();
        $profile = $this->vatProfile();
        $this->sale('2026-09-10', 100_000);
        $service = app(TaxReturnService::class);
        $me = $this->people['owner'];

        LedgerContext::run($ctx, function () use ($ctx, $profile, $service, $me): void {
            $start = fn (): TaxReturn => $service->start($ctx, 'vat201', CarbonImmutable::parse('2026-09-01'), CarbonImmutable::parse('2026-10-31'), 'Sep to Oct 2026', $profile, $me);
            [$first, $second] = [$start(), $start()];
            $this->assertTrue($first->is($second));

            $service->prepare($ctx, $first, $profile, $me);
            $this->refused(TaxException::class, fn () => $service->addAdjustment($ctx, $second, '18', 'other', 100, 'Found a late invoice', $me));
            $this->assertSame(0, $first->adjustments()->count());

            [$one, $two] = [$first->fresh(), $first->fresh()];
            $this->assertTrue($service->postSettlement($ctx, $one, $me)->is($service->postSettlement($ctx, $two, $me)));

            [$one, $two] = [$first->fresh(), $first->fresh()];
            $service->recordSubmission($ctx, $one, 'REF-1', CarbonImmutable::parse('2026-11-05'), $me);
            $this->refused(TaxException::class, fn () => $service->recordSubmission($ctx, $two, 'REF-2', CarbonImmutable::parse('2026-11-05'), $me));

            [$one, $two] = [$first->fresh(), $first->fresh()];
            $service->startRevision($ctx, $one, $me);
            $this->refused(TaxException::class, fn () => $service->startRevision($ctx, $two, $me));
            $this->assertSame(2, TaxReturn::query()->count());
        });
    }

    public function test_the_tax_calendar_made_twice_is_one_calendar(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00'));
        $ctx = $this->taxLedger();
        $profile = $this->vatProfile();
        LedgerContext::run($ctx, fn () => app(DeadlineGenerator::class)->generate($ctx, $profile));
        $once = DB::table('tax_deadlines')->count();
        LedgerContext::run($ctx, fn () => app(DeadlineGenerator::class)->generate($ctx, $profile));

        $this->assertGreaterThan(0, $once);
        $this->assertSame($once, DB::table('tax_deadlines')->count());
    }
}
