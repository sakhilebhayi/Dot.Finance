<?php

namespace Tests\Feature\Billing;

use App\Models\Billing\BillingEventOut;
use App\Models\Billing\BillingInvoice;
use App\Models\Billing\BillingPayment;
use App\Models\Billing\BillingProduct;
use App\Models\Billing\BillingSubscription;
use App\Models\Licences\PaystackPlan;
use App\Services\Billing\BillingWebhookProcessor;
use App\Services\Billing\PriceBook;
use App\Services\Licences\PaystackSignature;
use App\Services\Paystack\PaystackException;
use App\Services\Paystack\PaystackGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CallsBillingApi;
use Tests\Concerns\SimulatesRaces;
use Tests\Support\FakePaystackGateway;
use Tests\TestCase;

/** Central billing 2e: quotes, checkouts, verified payments, renewals, failures and cancellation for quantity-line subscriptions. */
class BillingSubscriptionsTest extends TestCase
{
    use CallsBillingApi;
    use RefreshDatabase;
    use SimulatesRaces;

    private const ACME = '8d1f6c1e-4b8a-4f43-9d1e-1f2a3b4c5d6e';

    private FakePaystackGateway $paystack;

    private string $account;

    private int $keyNo = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['paystack.secret_key' => 'sk_test_fake_key_for_tests']);
        $this->paystack = new FakePaystackGateway;
        $this->app->instance(PaystackGateway::class, $this->paystack);

        $this->billingPlatform('mines');
        $this->billingPlatform('infodot');
        $book = app(PriceBook::class);
        foreach ([['mines.allocation.adt', 150000, true], ['mines.allocation.heavy', 250000, true], ['mines.report', 10000, false]] as [$code, $cents, $incl]) {
            $this->api('PUT', "/api/billing/v1/products/{$code}", ['name' => $code, 'kind' => 'allocation', 'unit' => 'machine'])->assertStatus(201);
            $product = BillingProduct::query()->where('code', $code)->firstOrFail();
            $product->forceFill(['status' => BillingProduct::APPROVED])->save();
            $book->approve($book->propose($product, 'month', $cents, $incl, 'Owner'), 'Owner');
        }
        $this->account = $this->api('POST', '/api/billing/v1/accounts', ['company_uuid' => self::ACME, 'name' => 'Acme Mining', 'billing_email' => 'accounts@acme.test'])->json('account.id');
    }

    /** @param array<string, mixed> $body */
    private function api(string $method, string $path, array $body, string $platform = 'mines', ?string $key = null): TestResponse
    {
        return $this->billingCall($method, $path, $body, $platform, ['Idempotency-Key' => $key ?? 'test-key-'.(++$this->keyNo)]);
    }

    /** @return array<string, mixed> */
    private function basket(): array
    {
        return ['account' => $this->account, 'interval' => 'month', 'items' => [['product' => 'mines.allocation.adt', 'quantity' => 2], ['product' => 'mines.allocation.heavy', 'quantity' => 1]]];
    }

    private function paystackHook(array $payload): TestResponse
    {
        $raw = (string) json_encode($payload);

        return $this->call('POST', '/api/paystack/webhook', [], [], [], $this->transformHeadersToServerVars([
            'x-paystack-signature' => PaystackSignature::sign($raw, 'sk_test_fake_key_for_tests'), 'Content-Type' => 'application/json', 'Accept' => 'application/json',
        ]), $raw);
    }

    /** @return array{0: BillingSubscription, 1: string} a paid, linked subscription */
    private function paidSubscription(): array
    {
        $this->api('POST', '/api/billing/v1/checkouts', $this->basket())->assertStatus(201);
        $subscription = BillingSubscription::sole();
        $this->paystack->pay($subscription->paystack_reference, ['plan_code' => $subscription->paystack_plan_code]);
        $this->paystackHook(['event' => 'charge.success', 'data' => ['reference' => $subscription->paystack_reference]])->assertOk()->assertJsonPath('status', 'processed');
        $this->paystackHook(['event' => 'subscription.create', 'data' => ['subscription_code' => 'SUB_b1', 'email_token' => 'tok_b1', 'plan' => ['plan_code' => $subscription->paystack_plan_code], 'customer' => ['customer_code' => 'CUS_fake']]])->assertOk()->assertJsonPath('status', 'processed');

        return [$subscription->fresh(), $subscription->paystack_reference];
    }

    public function test_a_quote_prices_the_basket_from_the_price_book_with_vat_per_line(): void
    {
        $quote = $this->api('POST', '/api/billing/v1/quotes', ['interval' => 'month', 'items' => [['product' => 'mines.allocation.adt', 'quantity' => 2], ['product' => 'mines.report', 'quantity' => 3]]])
            ->assertOk()->json('quote');

        // ADT: R1 500 incl VAT x 2 = R3 000, of which VAT 391.30; report: R100 excl x 3 = R300 + VAT 45
        $this->assertSame(300000, $quote['lines'][0]['incl_cents']);
        $this->assertSame(39130, $quote['lines'][0]['vat_cents']);
        $this->assertSame(30000, $quote['lines'][1]['excl_cents']);
        $this->assertSame(4500, $quote['lines'][1]['vat_cents']);
        $this->assertSame(334500, $quote['total_cents']);
        $this->assertSame(334500, $quote['subtotal_cents'] + $quote['vat_cents']);
        $this->assertSame(1, $quote['lines'][0]['price_version']);
    }

    public function test_a_quote_refuses_what_the_platform_does_not_sell_and_never_takes_an_amount(): void
    {
        $this->api('POST', '/api/billing/v1/quotes', ['interval' => 'month', 'items' => [['product' => 'mines.allocation.adt', 'quantity' => 1]]], 'infodot')->assertStatus(422)->assertJsonPath('error.code', 'product_not_found');
        $this->api('POST', '/api/billing/v1/quotes', ['interval' => 'year', 'items' => [['product' => 'mines.allocation.adt', 'quantity' => 1]]])->assertStatus(422)->assertJsonPath('error.code', 'price_not_found');
        $this->api('POST', '/api/billing/v1/quotes', ['interval' => 'month', 'items' => [['product' => 'mines.allocation.adt', 'quantity' => 0]]])->assertStatus(422)->assertJsonPath('error.code', 'items_invalid');
        $this->api('POST', '/api/billing/v1/quotes', ['interval' => 'month', 'items' => [['product' => 'mines.allocation.adt', 'quantity' => 1], ['product' => 'mines.allocation.adt', 'quantity' => 1]]])->assertStatus(422);
        $this->api('POST', '/api/billing/v1/quotes', ['interval' => 'month', 'items' => [['product' => 'mines.allocation.adt', 'quantity' => 1, 'amount_cents' => 1]]])->assertOk()->assertJsonPath('quote.total_cents', 150000);
    }

    public function test_a_checkout_makes_a_pending_subscription_an_open_invoice_and_a_paystack_checkout(): void
    {
        $response = $this->api('POST', '/api/billing/v1/checkouts', $this->basket(), key: 'checkout-0001')->assertStatus(201)
            ->assertJsonPath('subscription.status', 'pending')->assertJsonPath('subscription.total_cents', 550000)->assertJsonPath('invoice.status', 'open')
            ->assertJsonPath('invoice.number', null)->assertJsonCount(2, 'subscription.items');

        $subscription = BillingSubscription::sole();
        $this->assertStringStartsWith('https://checkout.paystack.test/bil_', $response->json('checkout_url'));
        $this->assertSame('billing', PaystackPlan::sole()->product);
        $init = collect($this->paystack->calls)->firstWhere(0, 'initializeTransaction')[1];
        $this->assertSame(550000, $init['amountMinor']);
        $this->assertSame('accounts@acme.test', $init['email']);
        $this->assertSame($subscription->uuid, $init['metadata']['subscription']);

        // the same request again is answered from the stored reply: one subscription, one Paystack checkout
        $this->api('POST', '/api/billing/v1/checkouts', $this->basket(), key: 'checkout-0001')->assertStatus(201)->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame(1, BillingSubscription::count());
        $this->assertSame(1, $this->paystack->called('initializeTransaction'));
    }

    public function test_a_checkout_for_an_unlinked_account_or_with_payments_off_creates_nothing(): void
    {
        $this->api('POST', '/api/billing/v1/checkouts', $this->basket(), 'infodot')->assertStatus(404)->assertJsonPath('error.code', 'account_not_found');

        $this->paystack->on = false;
        $this->api('POST', '/api/billing/v1/checkouts', $this->basket())->assertStatus(503)->assertJsonPath('error.code', 'payments_unavailable');

        config(['paystack.secret_key' => 'sk_live_not_allowed', 'paystack.commercial.mode_url' => null]);
        $this->paystack->on = true;
        $this->api('POST', '/api/billing/v1/checkouts', $this->basket())->assertStatus(503);

        $this->assertSame(0, BillingSubscription::count());
        $this->assertSame(0, $this->paystack->called('initializeTransaction'));
    }

    public function test_if_paystack_cannot_start_the_checkout_the_subscription_is_abandoned(): void
    {
        $this->paystack->failNext = new PaystackException('down', 503, true);

        $this->api('POST', '/api/billing/v1/checkouts', $this->basket())->assertStatus(503);

        $this->assertSame('abandoned', BillingSubscription::sole()->status);
        $this->assertSame('void', BillingInvoice::sole()->status);
    }

    public function test_only_a_verified_payment_activates_the_subscription_pays_the_invoice_and_queues_one_event(): void
    {
        $this->api('POST', '/api/billing/v1/checkouts', $this->basket())->assertStatus(201);
        $subscription = BillingSubscription::sole();

        // the body says paid, Paystack does not: nothing changes and the delivery is retried
        $this->paystackHook(['event' => 'charge.success', 'data' => ['reference' => $subscription->paystack_reference]])->assertStatus(503);
        $this->assertSame('pending', $subscription->fresh()->status);

        $this->paystack->pay($subscription->paystack_reference);
        $this->paystackHook(['event' => 'charge.success', 'data' => ['reference' => $subscription->paystack_reference, 'id' => 2]])->assertOk();

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertTrue($subscription->current_period_end->gt($subscription->current_period_start));
        $invoice = BillingInvoice::sole();
        $this->assertSame('paid', $invoice->status);
        $this->assertSame('DB-'.str_pad((string) $invoice->id, 6, '0', STR_PAD_LEFT), $invoice->number);
        $this->assertSame(550000, BillingPayment::sole()->amount_cents);
        $event = BillingEventOut::sole();
        $this->assertSame('subscription.activated', $event->type);
        $this->assertSame(1, $event->sequence);
        $this->assertSame('active', $event->payload['subscription']['status']);
    }

    public function test_a_payment_of_the_wrong_amount_is_recorded_unmatched_and_grants_nothing(): void
    {
        $this->api('POST', '/api/billing/v1/checkouts', $this->basket())->assertStatus(201);
        $subscription = BillingSubscription::sole();
        $this->paystack->pay($subscription->paystack_reference, [], 100);

        $this->paystackHook(['event' => 'charge.success', 'data' => ['reference' => $subscription->paystack_reference]])->assertOk();

        $this->assertSame('pending', $subscription->fresh()->status);
        $this->assertTrue($subscription->fresh()->needs_review);
        $this->assertSame('unmatched', BillingPayment::sole()->status);
        $this->assertSame(0, BillingEventOut::count());
    }

    public function test_a_renewal_bills_the_same_lines_extends_the_period_and_is_granted_once(): void
    {
        [$subscription] = $this->paidSubscription();
        $firstEnd = $subscription->current_period_end;

        // a price rise after the purchase does not change what this subscription renews at
        $book = app(PriceBook::class);
        $adt = BillingProduct::query()->where('code', 'mines.allocation.adt')->firstOrFail();
        $book->approve($book->propose($adt, 'month', 999900, true, 'Owner'), 'Owner');

        $this->travelTo($firstEnd->copy()->subHour());
        $this->paystack->pay('renew_b1', ['plan_code' => $subscription->paystack_plan_code, 'customer_code' => 'CUS_fake'], 550000);
        $renewal = ['event' => 'charge.success', 'data' => ['reference' => 'renew_b1', 'subscription' => ['subscription_code' => 'SUB_b1']]];
        $this->paystackHook($renewal)->assertOk()->assertJsonPath('status', 'processed');
        $this->paystackHook(['event' => 'invoice.update', 'data' => ['invoice_code' => 'INV_1', 'paid' => true, 'status' => 'success', 'transaction' => ['reference' => 'renew_b1'], 'subscription' => ['subscription_code' => 'SUB_b1']]])->assertOk();

        $subscription->refresh();
        $this->assertTrue($subscription->current_period_start->equalTo($firstEnd));
        $this->assertSame(2, BillingPayment::count());
        $this->assertSame(2, BillingInvoice::where('status', 'paid')->count());
        $this->assertSame(550000, BillingInvoice::latest('id')->first()->total_cents);
        $this->assertSame(['subscription.activated', 'subscription.renewed'], BillingEventOut::orderBy('sequence')->pluck('type')->all());
        $this->assertSame([1, 2], BillingEventOut::orderBy('sequence')->pluck('sequence')->all());
    }

    public function test_a_failed_renewal_marks_past_due_and_a_later_payment_reactivates(): void
    {
        [$subscription] = $this->paidSubscription();

        $this->paystackHook(['event' => 'invoice.payment_failed', 'data' => ['invoice_code' => 'INV_f', 'subscription' => ['subscription_code' => 'SUB_b1']]])->assertOk()->assertJsonPath('status', 'processed');
        $this->assertSame('past_due', $subscription->fresh()->status);

        $this->paystack->pay('renew_ok', ['plan_code' => $subscription->paystack_plan_code], 550000);
        $this->paystackHook(['event' => 'charge.success', 'data' => ['reference' => 'renew_ok', 'subscription' => ['subscription_code' => 'SUB_b1']]])->assertOk();

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertSame(['subscription.activated', 'subscription.past_due', 'subscription.reactivated'], BillingEventOut::orderBy('sequence')->pluck('type')->all());
    }

    public function test_a_cancellation_stops_renewals_at_paystack_and_keeps_the_paid_period(): void
    {
        [$subscription] = $this->paidSubscription();
        $end = $subscription->current_period_end;

        $this->api('POST', "/api/billing/v1/subscriptions/{$subscription->uuid}/cancel", [])->assertOk()
            ->assertJsonPath('subscription.status', 'cancelled')->assertJsonPath('subscription.cancel_at_period_end', true)
            ->assertJsonPath('subscription.current_period_end', $end->utc()->toIso8601String());
        $this->assertSame(1, $this->paystack->called('disableSubscription'));

        // Paystack's own notice of the disable changes nothing more
        $this->paystackHook(['event' => 'subscription.disable', 'data' => ['subscription_code' => 'SUB_b1', 'status' => 'complete']])->assertOk()->assertJsonPath('status', 'ignored');
        $this->assertSame(1, BillingEventOut::where('type', 'subscription.cancelled')->count());
    }

    public function test_cancelling_an_unpaid_checkout_ends_it_and_voids_its_invoice(): void
    {
        $this->api('POST', '/api/billing/v1/checkouts', $this->basket())->assertStatus(201);
        $subscription = BillingSubscription::sole();

        $this->api('POST', "/api/billing/v1/subscriptions/{$subscription->uuid}/cancel", [])->assertOk()->assertJsonPath('subscription.status', 'ended');

        $this->assertSame('void', BillingInvoice::sole()->status);
        $this->assertSame(0, $this->paystack->called('disableSubscription'));
    }

    public function test_a_platform_sees_and_cancels_only_what_it_sold(): void
    {
        [$subscription] = $this->paidSubscription();
        $this->api('POST', '/api/billing/v1/accounts', ['company_uuid' => self::ACME, 'name' => 'Acme'], 'infodot')->assertOk();

        $this->billingCall('GET', "/api/billing/v1/accounts/{$this->account}/subscriptions")->assertOk()->assertJsonCount(1, 'subscriptions');
        $this->billingCall('GET', "/api/billing/v1/accounts/{$this->account}/subscriptions", platform: 'infodot')->assertOk()->assertJsonCount(0, 'subscriptions');
        $this->billingCall('GET', "/api/billing/v1/accounts/{$this->account}/invoices", platform: 'infodot')->assertOk()->assertJsonCount(0, 'invoices');
        $this->billingCall('GET', "/api/billing/v1/accounts/{$this->account}/invoices")->assertOk()->assertJsonCount(1, 'invoices')->assertJsonPath('invoices.0.status', 'paid');
        $this->api('POST', "/api/billing/v1/subscriptions/{$subscription->uuid}/cancel", [], 'infodot')->assertStatus(404);
        $this->assertSame('active', $subscription->fresh()->status);
    }

    public function test_a_subscription_notice_before_the_first_charge_waits_then_links(): void
    {
        $this->api('POST', '/api/billing/v1/checkouts', $this->basket())->assertStatus(201);
        $subscription = BillingSubscription::sole();
        $create = ['event' => 'subscription.create', 'data' => ['subscription_code' => 'SUB_early', 'email_token' => 'tok', 'plan' => ['plan_code' => $subscription->paystack_plan_code], 'customer' => ['customer_code' => 'CUS_fake']]];

        $this->paystackHook($create)->assertOk()->assertJsonPath('status', 'waiting');

        $this->paystack->pay($subscription->paystack_reference);
        $this->paystackHook(['event' => 'charge.success', 'data' => ['reference' => $subscription->paystack_reference]])->assertOk();
        $this->paystackHook($create)->assertOk()->assertJsonPath('status', 'processed');

        $this->assertSame('SUB_early', $subscription->fresh()->paystack_subscription_code);
        $this->assertNotSame('tok', (string) \DB::table('billing_subscriptions')->value('paystack_email_token'));
    }

    public function test_licence_and_gig_events_are_not_claimed_by_billing(): void
    {
        $billing = app(BillingWebhookProcessor::class);

        $this->assertFalse($billing->claims('charge.success', ['reference' => 'lic_somebatch']));
        $this->assertFalse($billing->claims('subscription.disable', ['subscription_code' => 'SUB_licence', 'plan' => ['plan_code' => 'PLN_licence']]));
        $this->assertTrue($billing->claims('charge.success', ['reference' => 'bil_abc']));
    }

    public function test_a_cancelled_checkout_paid_later_records_the_money_for_review_and_stops_paystacks_renewals(): void
    {
        $this->api('POST', '/api/billing/v1/checkouts', $this->basket())->assertStatus(201);
        $subscription = BillingSubscription::sole();
        $this->api('POST', "/api/billing/v1/subscriptions/{$subscription->uuid}/cancel", [])->assertOk()->assertJsonPath('subscription.status', 'ended');

        // the buyer still had the checkout page open and paid
        $this->paystack->pay($subscription->paystack_reference);
        $this->paystackHook(['event' => 'charge.success', 'data' => ['reference' => $subscription->paystack_reference]])->assertOk();
        $this->paystackHook(['event' => 'subscription.create', 'data' => ['subscription_code' => 'SUB_late', 'email_token' => 'tok_late', 'plan' => ['plan_code' => $subscription->paystack_plan_code], 'customer' => ['customer_code' => 'CUS_fake']]])
            ->assertOk()->assertJsonPath('status', 'processed');

        $subscription->refresh();
        $this->assertSame('ended', $subscription->status);
        $this->assertTrue($subscription->needs_review);
        $this->assertSame(550000, BillingPayment::sole()->amount_cents);
        $this->assertSame(1, $this->paystack->called('disableSubscription'));
        $this->assertSame('SUB_late', collect($this->paystack->calls)->firstWhere(0, 'disableSubscription')[1]['subscriptionCode']);
        $this->assertSame(0, BillingEventOut::count());
    }

    public function test_a_subscription_cancelled_before_paystack_names_it_is_stopped_when_it_does(): void
    {
        $this->api('POST', '/api/billing/v1/checkouts', $this->basket())->assertStatus(201);
        $subscription = BillingSubscription::sole();
        $this->paystack->pay($subscription->paystack_reference);
        $this->paystackHook(['event' => 'charge.success', 'data' => ['reference' => $subscription->paystack_reference]])->assertOk();

        $this->api('POST', "/api/billing/v1/subscriptions/{$subscription->uuid}/cancel", [])->assertOk()->assertJsonPath('subscription.status', 'cancelled');
        $this->assertSame(0, $this->paystack->called('disableSubscription'));
        $this->assertTrue($subscription->fresh()->needs_review);

        // Paystack cannot be reached the first time: nothing is linked, the event is tried again
        $this->paystack->failNext = new PaystackException('down', 503, true);
        $create = ['event' => 'subscription.create', 'data' => ['subscription_code' => 'SUB_c', 'email_token' => 'tok_c', 'plan' => ['plan_code' => $subscription->paystack_plan_code], 'customer' => ['customer_code' => 'CUS_fake']]];
        $this->assertGreaterThanOrEqual(500, $this->paystackHook($create)->status());
        $this->assertNull($subscription->fresh()->paystack_subscription_code);

        $this->paystackHook($create)->assertOk()->assertJsonPath('status', 'processed');
        $this->assertSame('SUB_c', $subscription->fresh()->paystack_subscription_code);
        $this->assertSame('cancelled', $subscription->fresh()->status);
    }

    public function test_an_event_written_at_the_same_moment_takes_the_next_sequence_without_losing_the_payment(): void
    {
        $this->api('POST', '/api/billing/v1/checkouts', $this->basket())->assertStatus(201);
        $subscription = BillingSubscription::sole();
        $this->raceAfterQuery('max("sequence")', fn () => \DB::table('billing_events_out')->insert([
            'event_id' => (string) Str::uuid(), 'billing_platform_id' => $subscription->billing_platform_id, 'billing_account_id' => $subscription->billing_account_id,
            'sequence' => 1, 'type' => 'subscription.other', 'payload' => '{}', 'status' => 'pending', 'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]));

        $this->paystack->pay($subscription->paystack_reference);
        $this->paystackHook(['event' => 'charge.success', 'data' => ['reference' => $subscription->paystack_reference]])->assertOk()->assertJsonPath('status', 'processed');

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertSame(2, BillingEventOut::where('type', 'subscription.activated')->sole()->sequence);
    }
}
