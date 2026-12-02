<?php

namespace Tests\Feature\Ea3;

use App\Enums\FinanceRole;
use App\Models\Controls\LedgerMemberRole;
use App\Models\Sales\SalesRefund;
use App\Models\User;
use App\Services\Controls\ApprovalPolicies;
use App\Services\Sales\ReceiptService;
use App\Support\Ledger\LedgerContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSales;
use Tests\TestCase;

/** EA-3 (S-01): a refund is money out: it needs record-payment (an approver alone cannot) and follows the payment approval policy. */
class RefundDutiesTest extends TestCase
{
    use BuildsSales;
    use RefreshDatabase;

    private function refundBody(int $paymentId, string $amount = '10.00'): array
    {
        return ['source_payment_id' => $paymentId, 'amount' => $amount, 'cash_account_id' => $this->bank->id, 'paid_on' => now()->toDateString(), 'reason' => 'Overpaid', 'idempotency_key' => 'r-'.uniqid()];
    }

    private function receivedPayment()
    {
        return LedgerContext::run($this->ledger, fn () => app(ReceiptService::class)->receive($this->ledger, $this->owner, [
            'party_id' => $this->customer->id, 'cash_account_id' => $this->bank->id, 'amount_cents' => 100_000, 'paid_on' => now()->toDateString(),
            'idempotency_key' => 'k-'.uniqid(), 'allocations' => [],
        ]))['payment'];
    }

    private function salesMember(string $infodot, ?FinanceRole $grant = null): User
    {
        $user = $this->memberOf($this->company, $infodot);
        if ($grant !== null) {
            LedgerMemberRole::create(['team_id' => $this->company->id, 'member_user_id' => $user->id, 'role' => $grant->value, 'granted_by' => $this->owner->id, 'granted_at' => now()]);
        }

        return $user->fresh();
    }

    public function test_an_approver_alone_cannot_record_a_refund(): void
    {
        $this->setUpSales();
        $payment = $this->receivedPayment();
        $approver = $this->salesMember('viewer', FinanceRole::Approver);

        $this->inCompany($approver, $this->company)->post(route('sales.refunds.store'), $this->refundBody($payment->id))->assertForbidden();

        $this->assertSame(0, SalesRefund::query()->forContext($this->ledger)->count());
    }

    public function test_a_person_who_records_payments_can_refund_when_no_policy_covers_it(): void
    {
        $this->setUpSales();
        $payment = $this->receivedPayment();
        $bookkeeper = $this->salesMember('editor');

        $this->inCompany($bookkeeper, $this->company)->post(route('sales.refunds.store'), $this->refundBody($payment->id))->assertSessionHasNoErrors();

        $this->assertSame(1, SalesRefund::query()->forContext($this->ledger)->count());
    }

    public function test_a_refund_over_the_payment_policy_is_refused_even_for_the_owner(): void
    {
        $this->setUpSales();
        $payment = $this->receivedPayment();
        app(ApprovalPolicies::class)->create($this->owner, $this->ledger, ['subject_type' => 'payment', 'name' => 'Payments', 'threshold_cents' => 5_000, 'currency' => 'ZAR', 'steps_required' => 1]);

        $this->inCompany($this->owner, $this->company)->post(route('sales.refunds.store'), $this->refundBody($payment->id, '60.00'))->assertSessionHasErrors();
        $this->assertSame(0, SalesRefund::query()->forContext($this->ledger)->count());

        // under the threshold the policy does not apply
        $this->post(route('sales.refunds.store'), $this->refundBody($payment->id, '10.00'))->assertSessionHasNoErrors();
        $this->assertSame(1, SalesRefund::query()->forContext($this->ledger)->count());
    }
}
