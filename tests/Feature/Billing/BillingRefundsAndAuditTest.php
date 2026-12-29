<?php

namespace Tests\Feature\Billing;

use App\Models\Billing\BillingAuditEntry;
use App\Models\Billing\BillingEventOut;
use App\Models\Billing\BillingPayment;
use App\Models\Billing\BillingRefund;
use App\Models\User;
use App\Services\Billing\BillingAudit;
use App\Services\Billing\BillingRefunds;
use App\Services\Paystack\PaystackException;
use DomainException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\ChangesTablesInATest;
use Tests\Concerns\SimulatesRaces;
use Throwable;

/** Central billing 2g: refund requests and approvals, and the hash-chained billing audit. */
class BillingRefundsAndAuditTest extends BillingSalesTestCase
{
    use ChangesTablesInATest;
    use SimulatesRaces;

    private function refundRequest(string $reference, array $body = [], string $platform = 'mines')
    {
        return $this->api('POST', '/api/billing/v1/refund-requests', $body + ['payment' => $reference, 'reason' => 'Machine returned in the first week'], $platform);
    }

    private function approver(): User
    {
        return User::factory()->create();
    }

    public function test_a_platform_asks_for_a_refund_and_nothing_moves_until_a_person_approves_and_paystack_confirms(): void
    {
        [, $reference] = $this->paidSubscription();

        $refund = $this->refundRequest($reference, ['amount_cents' => 150000])->assertStatus(201)
            ->assertJsonPath('refund.status', 'requested')->assertJsonPath('refund.amount_cents', 150000)->json('refund');
        $this->assertSame(0, $this->paystack->called('refund'));
        $this->assertSame(0, BillingPayment::sole()->refunded_cents);

        $approved = app(BillingRefunds::class)->approve(BillingRefund::sole(), $this->approver(), 'Agreed with the customer');
        $this->assertSame('approved', $approved->status);
        $this->assertSame(1, $this->paystack->called('refund'));
        $call = collect($this->paystack->calls)->firstWhere(0, 'refund')[1];
        $this->assertSame([$reference, 150000], [$call['transactionReference'], $call['amountMinor']]);
        $this->assertSame(0, BillingPayment::sole()->refunded_cents);

        $this->paystackHook(['event' => 'refund.processed', 'data' => ['id' => $approved->paystack_refund_id, 'transaction_reference' => $reference, 'amount' => 150000]])->assertOk();

        $this->assertSame('processed', BillingRefund::sole()->status);
        $this->assertSame(150000, BillingPayment::sole()->refunded_cents);
        $this->assertSame('partially_refunded', BillingPayment::sole()->status);
        $event = BillingEventOut::where('type', 'refund.processed')->sole();
        $this->assertSame($refund['id'], $event->payload['refund']['id']);
        $this->assertSame('active', BillingRefund::sole()->payment->subscription->status, 'access is the platform\'s call');
    }

    public function test_a_platform_cannot_ask_for_more_than_is_left_or_for_another_platforms_payment(): void
    {
        [, $reference] = $this->paidSubscription();

        $this->refundRequest($reference, ['amount_cents' => 400000])->assertStatus(201);
        $this->refundRequest($reference, ['amount_cents' => 150001])->assertStatus(422)->assertJsonPath('error.code', 'amount_invalid');
        $this->refundRequest($reference, ['amount_cents' => 150000])->assertStatus(201);
        $this->refundRequest($reference, ['amount_cents' => 1])->assertStatus(422);
        $this->refundRequest($reference, ['amount_cents' => 0])->assertStatus(422);
        $this->refundRequest($reference, ['reason' => ''])->assertStatus(422)->assertJsonPath('error.code', 'reason_required');
        $this->refundRequest($reference, [], 'infodot')->assertStatus(404)->assertJsonPath('error.code', 'payment_not_found');
        $this->refundRequest('bil_nothing')->assertStatus(404);
    }

    public function test_a_request_is_decided_once_and_a_rejection_frees_the_amount(): void
    {
        [, $reference] = $this->paidSubscription();
        $this->refundRequest($reference)->assertStatus(201);
        $refunds = app(BillingRefunds::class);
        $refund = BillingRefund::sole();

        $this->assertSame(0, $refunds->refundable(BillingPayment::sole()));
        try {
            $refunds->reject($refund, $this->approver(), '');
            $this->fail('a rejection needs a note');
        } catch (DomainException $e) {
            $this->assertSame('note_required', $e->getMessage());
        }
        $refunds->reject($refund, $this->approver(), 'Outside the refund window');
        $this->assertSame(550000, $refunds->refundable(BillingPayment::sole()));

        $this->expectExceptionMessage('refund_not_requested');
        $refunds->approve($refund->fresh(), $this->approver());
    }

    public function test_a_paystack_error_puts_the_request_back_for_another_try(): void
    {
        [, $reference] = $this->paidSubscription();
        $this->refundRequest($reference)->assertStatus(201);
        $this->paystack->failNext = new PaystackException('down', 503, true);

        try {
            app(BillingRefunds::class)->approve(BillingRefund::sole(), $this->approver());
            $this->fail('expected paystack_refused');
        } catch (DomainException $e) {
            $this->assertSame('paystack_refused', $e->getMessage());
        }

        $refund = BillingRefund::sole();
        $this->assertSame('requested', $refund->status);
        $this->assertNull($refund->decided_by_user_id);
        $this->assertStringContainsString('Paystack', (string) $refund->last_error);

        app(BillingRefunds::class)->approve($refund, $this->approver());
        $this->assertSame('approved', BillingRefund::sole()->status);
    }

    public function test_approval_follows_the_same_payment_switch_as_checkout(): void
    {
        [, $reference] = $this->paidSubscription();
        $this->refundRequest($reference)->assertStatus(201);
        $this->paystack->on = false;

        $this->expectExceptionMessage('payments_unavailable');
        app(BillingRefunds::class)->approve(BillingRefund::sole(), $this->approver());
    }

    public function test_a_refund_made_outside_finance_still_counts_and_is_audited(): void
    {
        [, $reference] = $this->paidSubscription();

        $this->paystackHook(['event' => 'refund.processed', 'data' => ['id' => 'rf_dashboard', 'transaction_reference' => $reference, 'amount' => 1000]])->assertOk();

        $this->assertSame(1000, BillingPayment::sole()->refunded_cents);
        $row = BillingAuditEntry::where('action', 'refund.processed')->where('subject_type', 'payment')->sole();
        $this->assertTrue($row->detailsArray()['outside_finance']);
    }

    public function test_every_step_is_in_an_intact_chain_without_emails_or_secrets(): void
    {
        $this->artisan('billing:key', ['platform' => 'mines', '--new' => true])->assertSuccessful();
        [, $reference] = $this->paidSubscription();
        $this->refundRequest($reference)->assertStatus(201);
        app(BillingRefunds::class)->approve(BillingRefund::sole(), $this->approver());

        $actions = BillingAuditEntry::orderBy('sequence')->pluck('action')->all();
        foreach (['product.registered', 'price.proposed', 'price.approved', 'key.issued', 'payment.recorded', 'subscription.activated', 'subscription.linked', 'refund.requested', 'refund.approved'] as $action) {
            $this->assertContains($action, $actions);
        }
        $this->assertSame([], app(BillingAudit::class)->verify());
        $this->artisan('billing:audit-verify')->assertSuccessful();

        $all = BillingAuditEntry::all()->map(fn ($r) => $r->actor.' '.$r->details)->implode("\n");
        $this->assertStringNotContainsString('@', $all);
        $this->assertStringNotContainsString('tok_b1', $all);
        $this->assertSame([], array_values(array_filter(BillingAuditEntry::all()->pluck('sequence')->all(), fn ($s, $i) => $s !== $i + 1, ARRAY_FILTER_USE_BOTH)));
    }

    public function test_the_chain_cannot_be_changed_and_a_change_made_behind_its_back_is_found(): void
    {
        $audit = app(BillingAudit::class);
        $first = $audit->record('test.one', 'thing', 'a', 'system', ['n' => 1]);
        $audit->record('test.two', 'thing', 'b', 'system', ['n' => 2]);

        $this->assertThrows(fn () => $first->forceFill(['actor' => 'someone'])->save(), LogicException::class);
        $this->assertThrows(fn () => BillingAuditEntry::query()->whereKey($first->id)->update(['actor' => 'x']), LogicException::class);
        $this->assertThrows(fn () => BillingAuditEntry::query()->whereKey($first->id)->delete(), LogicException::class);
        // The database itself refuses too (in a savepoint, so the refusal does not end the test's own transaction on Postgres).
        $this->assertThrows(fn () => DB::transaction(fn () => DB::table('billing_audit')->where('id', $first->id)->update(['actor' => 'x'])), Throwable::class);

        // Someone with the database's own powers lifts the guard and edits a row: the walk finds it.
        $this->withoutAuditGuard(fn () => DB::table('billing_audit')->where('id', $first->id)->update(['details' => '{"n":9}']));
        $problems = $audit->verify();
        $this->assertNotEmpty($problems);
        $this->assertStringContainsString("Row {$first->sequence} no longer matches", $problems[0]);
        $this->artisan('billing:audit-verify')->assertFailed();
    }

    public function test_two_rows_written_at_once_take_the_next_numbers_inside_a_transaction(): void
    {
        $audit = app(BillingAudit::class);
        $audit->record('test.one', 'thing', 'a', 'system');
        $this->raceAfterQuery('from "billing_audit" order by "sequence" desc', function () use ($audit) {
            $audit->record('test.parallel', 'thing', 'p', 'system');
        });

        DB::transaction(fn () => $audit->record('test.two', 'thing', 'b', 'system'));

        $this->assertSame(['test.one', 'test.parallel', 'test.two'], BillingAuditEntry::where('action', 'like', 'test.%')->orderBy('sequence')->pluck('action')->all());
        $this->assertSame([], $audit->verify());
    }

    public function test_details_are_hashed_in_one_order_whatever_order_they_were_given_in(): void
    {
        $this->assertSame(BillingAudit::canonical(['b' => 1, 'a' => ['y' => 2, 'x' => 1]]), BillingAudit::canonical(['a' => ['x' => 1, 'y' => 2], 'b' => 1]));
    }

    private function withoutAuditGuard(callable $change): void
    {
        $driver = DB::getDriverName();
        if ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER billing_audit_no_update');
            $change();
            DB::unprepared("CREATE TRIGGER billing_audit_no_update BEFORE UPDATE ON billing_audit BEGIN SELECT RAISE(ABORT, 'billing audit rows are append-only'); END");
        } elseif ($driver === 'mysql') {
            $guard = DB::selectOne('SHOW CREATE TRIGGER billing_audit_no_update')->{'SQL Original Statement'};
            $this->changeTables(fn () => DB::unprepared('DROP TRIGGER billing_audit_no_update'));
            $change();
            $this->changeTables(fn () => DB::unprepared($guard));
        } else {
            DB::unprepared('ALTER TABLE billing_audit DISABLE TRIGGER billing_audit_immutable');
            $change();
            DB::unprepared('ALTER TABLE billing_audit ENABLE TRIGGER billing_audit_immutable');
        }
    }
}
