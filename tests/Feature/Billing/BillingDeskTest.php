<?php

namespace Tests\Feature\Billing;

use App\Enums\FinanceRole;
use App\Models\Billing\BillingPrice;
use App\Models\Billing\BillingProduct;
use App\Models\Billing\BillingRefund;
use App\Models\Team;
use App\Models\User;
use App\Services\Billing\PriceBook;
use Tests\Concerns\BuildsCompanyLedgers;
use Tests\Concerns\BuildsControlsFixtures;

/**
 * Central billing 2g: the billing desk. Billing is an operator right held only in the seller's own ledger: an owner of any other
 * business ledger in Finance is refused everywhere, and refunds also need the right to approve payments.
 */
class BillingDeskTest extends BillingSalesTestCase
{
    use BuildsCompanyLedgers;
    use BuildsControlsFixtures;

    private User $owner;

    private Team $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user();
        $this->seller = $this->company($this->owner, 'Dot Ecosystem (Pty) Ltd');
        config(['licences.seller.team_uuid' => $this->seller->infodot_team_uuid]);
    }

    private function refundWaiting(): BillingRefund
    {
        [, $reference] = $this->paidSubscription();
        $this->api('POST', '/api/billing/v1/refund-requests', ['payment' => $reference, 'reason' => 'Machine returned'])->assertStatus(201);

        return BillingRefund::sole();
    }

    public function test_the_sellers_owner_sees_what_is_waiting_and_decides_it(): void
    {
        $refund = $this->refundWaiting();
        $this->api('PUT', '/api/billing/v1/products/mines.extra', ['name' => 'Extra shift report', 'kind' => 'one_off', 'unit' => 'report'])->assertStatus(201);
        $product = BillingProduct::where('code', 'mines.extra')->sole();
        $proposal = app(PriceBook::class)->propose(BillingProduct::where('code', 'mines.report')->sole(), 'month', 12000, false, 'Owner');

        $this->inCompany($this->owner, $this->seller)->get(route('billing.desk'))->assertOk()
            ->assertSee('Refund for Acme Mining')->assertSee('Extra shift report')->assertSee('mines.report, version 2')->assertSee('Waiting (3)');

        $this->inCompany($this->owner, $this->seller)->post(route('billing.products.approve', $product))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved', $product->fresh()->status);

        $this->inCompany($this->owner, $this->seller)->post(route('billing.prices.reject', $proposal))->assertSessionHasNoErrors();
        $this->assertSame('rejected', BillingPrice::find($proposal->id)->status);

        $this->inCompany($this->owner, $this->seller)->post(route('billing.refunds.reject', $refund), ['note' => ''])->assertSessionHasErrors('note');
        $this->inCompany($this->owner, $this->seller)->post(route('billing.refunds.approve', $refund), ['note' => 'Agreed'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $refund->fresh()->status);
        $this->assertSame($this->owner->id, $refund->fresh()->decided_by_user_id);

        // decided already: a second click says so instead of acting twice
        $this->inCompany($this->owner, $this->seller)->from(route('billing.desk'))->post(route('billing.refunds.approve', $refund))->assertSessionHasErrors('billing');
        $this->assertSame(1, $this->paystack->called('refund'));
    }

    public function test_an_owner_of_any_other_business_ledger_is_refused_everywhere(): void
    {
        $refund = $this->refundWaiting();
        $proposal = app(PriceBook::class)->propose(BillingProduct::where('code', 'mines.report')->sole(), 'month', 12000, false, 'Owner');
        $other = $this->user();
        $theirs = $this->company($other, 'Acme Mining (Pty) Ltd');

        $this->inCompany($other, $theirs)->get(route('billing.desk'))->assertForbidden();
        $this->inCompany($other, $theirs)->get(route('billing.desk', ['tab' => 'audit']))->assertForbidden();
        $this->inCompany($other, $theirs)->post(route('billing.prices.approve', $proposal))->assertForbidden();
        $this->inCompany($other, $theirs)->post(route('billing.refunds.approve', $refund))->assertForbidden();
        $this->inPersonal($other)->get(route('billing.desk'))->assertForbidden();

        // the seller's owner, but working in their personal ledger: also refused
        $this->inPersonal($this->owner)->get(route('billing.desk'))->assertForbidden();

        $this->assertSame('proposed', BillingPrice::find($proposal->id)->status);
        $this->assertSame('requested', $refund->fresh()->status);
        $this->assertSame(0, $this->paystack->called('refund'));
    }

    public function test_with_no_seller_set_up_nobody_is_a_billing_operator(): void
    {
        config(['licences.seller.team_uuid' => null]);

        $this->inCompany($this->owner, $this->seller)->get(route('billing.desk'))->assertForbidden();
    }

    public function test_seller_members_below_finance_manager_are_refused_and_refunds_need_approve_payment(): void
    {
        $refund = $this->refundWaiting();
        $accountant = $this->memberOf($this->seller, 'editor');
        $this->grant($this->seller, $accountant, FinanceRole::Accountant, $this->owner);
        $this->inCompany($accountant, $this->seller)->get(route('billing.desk'))->assertForbidden();

        $manager = $this->memberOf($this->seller, 'admin');
        $this->grant($this->seller, $manager, FinanceRole::FinanceManager, $this->owner);
        $this->inCompany($manager, $this->seller)->get(route('billing.desk'))->assertOk();
        $this->inCompany($manager, $this->seller)->post(route('billing.refunds.approve', $refund))->assertSessionHasNoErrors();
        $this->assertSame('approved', $refund->fresh()->status);
    }

    public function test_the_audit_tab_shows_the_chain_intact_and_names_people_not_emails(): void
    {
        $refund = $this->refundWaiting();
        $this->inCompany($this->owner, $this->seller)->post(route('billing.refunds.approve', $refund));

        $this->inCompany($this->owner, $this->seller)->get(route('billing.desk', ['tab' => 'audit']))->assertOk()
            ->assertSee('Intact')->assertSee('Refund approved')->assertSee($this->owner->name)->assertDontSee('accounts@acme.test');
    }

    public function test_the_review_tab_lists_subscriptions_that_need_a_look(): void
    {
        [$subscription] = $this->paidSubscription();
        $subscription->forceFill(['needs_review' => true])->save();

        $this->inCompany($this->owner, $this->seller)->get(route('billing.desk', ['tab' => 'review']))->assertOk()
            ->assertSee('Needs a look (1)')->assertSee($subscription->uuid)->assertSee('Acme Mining');
    }
}
