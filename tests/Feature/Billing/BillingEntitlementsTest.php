<?php

namespace Tests\Feature\Billing;

use App\Models\Billing\BillingEventOut;
use App\Models\Billing\BillingPlatform;
use App\Models\Billing\BillingSubscription;
use App\Services\Billing\BillingSignature;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Central billing 2f: the entitlement answer, signed event delivery with retries, and the sweep that turns time into events. */
class BillingEntitlementsTest extends BillingSalesTestCase
{
    private function entitlements(string $platform = 'mines'): array
    {
        return collect($this->billingCall('GET', "/api/billing/v1/accounts/{$this->account}/entitlements", platform: $platform)->assertOk()->json('entitlements'))->keyBy('product')->all();
    }

    public function test_before_paying_every_product_reads_none(): void
    {
        $this->api('POST', '/api/billing/v1/checkouts', $this->basket())->assertStatus(201);

        $rows = $this->entitlements();
        $this->assertSame(['mines.allocation.adt', 'mines.allocation.heavy', 'mines.report'], array_keys($rows));
        $this->assertSame('none', $rows['mines.allocation.adt']['status']);
        $this->assertSame(0, $rows['mines.allocation.adt']['quantity']);
    }

    public function test_a_paid_subscription_grants_its_quantities_until_the_period_end(): void
    {
        [$subscription] = $this->paidSubscription();

        $rows = $this->entitlements();
        $this->assertSame('active', $rows['mines.allocation.adt']['status']);
        $this->assertSame(2, $rows['mines.allocation.adt']['quantity']);
        $this->assertSame(1, $rows['mines.allocation.heavy']['quantity']);
        $this->assertSame('none', $rows['mines.report']['status']);
        $this->assertSame($subscription->current_period_end->utc()->toIso8601String(), $rows['mines.allocation.adt']['period_end']);
    }

    public function test_two_subscriptions_add_up(): void
    {
        $this->paidSubscription();
        $this->api('POST', '/api/billing/v1/checkouts', ['account' => $this->account, 'interval' => 'month', 'items' => [['product' => 'mines.allocation.adt', 'quantity' => 3]]])->assertStatus(201);
        $second = BillingSubscription::latest('id')->first();
        $this->paystack->pay($second->paystack_reference);
        $this->paystackHook(['event' => 'charge.success', 'data' => ['reference' => $second->paystack_reference]])->assertOk();

        $this->assertSame(5, $this->entitlements()['mines.allocation.adt']['quantity']);
    }

    public function test_a_failed_renewal_gives_grace_then_suspends_and_paying_restores(): void
    {
        [$subscription] = $this->paidSubscription();
        $this->paystackHook(['event' => 'invoice.payment_failed', 'data' => ['invoice_code' => 'INV_f', 'subscription' => ['subscription_code' => 'SUB_b1']]])->assertOk();

        $rows = $this->entitlements();
        $this->assertSame('grace', $rows['mines.allocation.adt']['status']);
        $this->assertSame(2, $rows['mines.allocation.adt']['quantity']);
        $this->assertSame($subscription->current_period_end->addDays(14)->utc()->toIso8601String(), $rows['mines.allocation.adt']['grace_end']);

        $this->travelTo($subscription->current_period_end->addDays(15));
        $rows = $this->entitlements();
        $this->assertSame('suspended', $rows['mines.allocation.adt']['status']);
        $this->assertSame(0, $rows['mines.allocation.adt']['quantity']);

        $this->artisan('billing:sweep')->assertSuccessful();
        $this->artisan('billing:sweep')->assertSuccessful();
        $this->assertSame(1, BillingEventOut::where('type', 'subscription.suspended')->count());

        $this->paystack->pay('late_pay', ['plan_code' => $subscription->paystack_plan_code], 550000);
        $this->paystackHook(['event' => 'charge.success', 'data' => ['reference' => 'late_pay', 'subscription' => ['subscription_code' => 'SUB_b1']]])->assertOk();
        $this->assertSame('active', $this->entitlements()['mines.allocation.adt']['status']);
        $this->assertNull($subscription->fresh()->suspended_at);

        // it lapses again: suspended and announced a second time
        $this->paystackHook(['event' => 'invoice.payment_failed', 'data' => ['invoice_code' => 'INV_f2', 'subscription' => ['subscription_code' => 'SUB_b1']]])->assertOk();
        $this->travelTo($subscription->fresh()->current_period_end->addDays(15));
        $this->artisan('billing:sweep')->assertSuccessful();
        $this->assertSame('suspended', $this->entitlements()['mines.allocation.adt']['status']);
        $this->assertSame(2, BillingEventOut::where('type', 'subscription.suspended')->count());
    }

    public function test_a_renewal_notice_that_has_not_arrived_yet_keeps_access_for_a_short_while(): void
    {
        [$subscription] = $this->paidSubscription();

        $this->travelTo($subscription->current_period_end->addDays(2));
        $this->assertSame('active', $this->entitlements()['mines.allocation.adt']['status']);

        $this->travelTo($subscription->current_period_end->addDays(4));
        $this->assertSame('grace', $this->entitlements()['mines.allocation.adt']['status']);
    }

    public function test_a_cancelled_subscription_keeps_access_to_the_period_end_then_ends_with_one_event(): void
    {
        [$subscription] = $this->paidSubscription();
        $this->api('POST', "/api/billing/v1/subscriptions/{$subscription->uuid}/cancel", [])->assertOk();

        $rows = $this->entitlements();
        $this->assertSame('active', $rows['mines.allocation.adt']['status']);
        $this->assertTrue($rows['mines.allocation.adt']['cancel_at_period_end']);

        $this->travelTo($subscription->current_period_end->addMinute());
        $this->assertSame('none', $this->entitlements()['mines.allocation.adt']['status']);
        $this->artisan('billing:sweep')->assertSuccessful();
        $this->artisan('billing:sweep')->assertSuccessful();
        $this->assertSame('ended', $subscription->fresh()->status);
        $this->assertSame(1, BillingEventOut::where('type', 'subscription.ended')->count());
    }

    public function test_a_platform_reads_only_its_own_products_and_linked_accounts(): void
    {
        $this->paidSubscription();

        $this->billingCall('GET', "/api/billing/v1/accounts/{$this->account}/entitlements", platform: 'infodot')->assertStatus(404);
        $this->api('POST', '/api/billing/v1/accounts', ['company_uuid' => self::ACME, 'name' => 'Acme'], 'infodot')->assertOk();
        $this->assertSame([], $this->entitlements('infodot'));
    }

    public function test_events_carry_the_whole_entitlement_answer_and_a_payment_can_be_looked_up(): void
    {
        [, $reference] = $this->paidSubscription();

        $event = BillingEventOut::where('type', 'subscription.activated')->sole();
        $adt = collect($event->payload['entitlements'])->firstWhere('product', 'mines.allocation.adt');
        $this->assertSame(['active', 2], [$adt['status'], $adt['quantity']]);

        $this->billingCall('GET', "/api/billing/v1/payments/{$reference}")->assertOk()->assertJsonPath('payment.status', 'paid')->assertJsonPath('payment.amount_cents', 550000);
        $this->billingCall('GET', "/api/billing/v1/payments/{$reference}", platform: 'infodot')->assertStatus(404);
    }

    public function test_events_are_delivered_signed_in_sequence_and_retried_with_growing_waits(): void
    {
        BillingPlatform::query()->where('code', 'mines')->update(['webhook_url' => 'https://mines.test/billing/events']);
        $calls = 0;
        Http::fake(['mines.test/*' => function () use (&$calls) {
            return ++$calls === 1 ? Http::response('down', 500) : Http::response(['ok' => true], 200);
        }]);
        $this->paidSubscription();

        $this->artisan('billing:push-events')->assertSuccessful();
        $event = BillingEventOut::sole();
        $this->assertSame('pending', $event->status);
        $this->assertSame(1, $event->attempts);
        $this->assertSame('HTTP 500', $event->last_error);
        $this->assertTrue($event->next_attempt_at->isFuture());

        $this->travel(2)->minutes();
        $this->artisan('billing:push-events')->assertSuccessful();
        $this->assertSame('sent', $event->fresh()->status);

        Http::assertSent(function (Request $request) {
            $secret = $this->billingKeys['mines']['secret'];
            $ts = (int) $request->header('X-Dot-Timestamp')[0];

            return $request->url() === 'https://mines.test/billing/events'
                && BillingSignature::matches($secret, $ts, 'POST', '/billing/events', $request->body(), $request->header('X-Dot-Signature')[0])
                && $request['sequence'] === 1 && $request['type'] === 'subscription.activated' && $request->header('X-Dot-Event-Id')[0] === $request['event_id'];
        });
    }

    public function test_an_event_that_keeps_failing_is_given_up_for_a_person_to_look_at(): void
    {
        config(['billing.event_max_attempts' => 2]);
        BillingPlatform::query()->where('code', 'mines')->update(['webhook_url' => 'https://mines.test/billing/events']);
        Http::fake(['mines.test/*' => Http::response('no', 503)]);
        $this->paidSubscription();

        $this->artisan('billing:push-events')->assertSuccessful();
        $this->travel(5)->minutes();
        $this->artisan('billing:push-events')->assertFailed();

        $this->assertSame('failed', BillingEventOut::sole()->status);
    }

    public function test_a_platform_without_a_webhook_url_keeps_its_events_waiting(): void
    {
        Http::fake();
        $this->paidSubscription();

        $this->artisan('billing:push-events')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame('pending', BillingEventOut::sole()->status);
    }
}
