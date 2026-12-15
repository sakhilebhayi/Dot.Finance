<?php

namespace Tests\Feature\Licences;

use App\Models\Licences\LicenceBatch;
use App\Models\Licences\LicenceOutboxEvent;
use App\Models\Licences\LicencePayment;
use App\Models\Licences\PaystackWebhookEvent;
use App\Services\Paystack\PaystackException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsLicences;
use Tests\TestCase;

/** Central billing 2a: events that arrive early wait and are replayed, late notices do not undo newer state, bodies are kept encrypted. */
class PaystackWebhookReplayTest extends TestCase
{
    use BuildsLicences;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLicences();
        $this->configureWebhook();
        $this->configurePush();
        Http::fake(['infodot.test/*' => Http::response(['status' => 'applied'], 200)]);
    }

    /** @return array{0: LicenceBatch, 1: string} a paid batch linked to SUB_1 */
    private function paidAndLinked(): array
    {
        [$batch, $ref] = $this->checkedOut();
        $this->paystack->pay($ref, ['plan_code' => 'PLN_fake1'], 29700);
        $this->webhook($this->chargeSuccess($ref))->assertOk();
        $this->webhook($this->subscriptionCreate())->assertOk();

        return [$batch->fresh(), $ref];
    }

    /** @return array<string, mixed> */
    private function subscriptionCreate(): array
    {
        return ['event' => 'subscription.create', 'data' => ['subscription_code' => 'SUB_1', 'email_token' => 'tok', 'plan' => ['plan_code' => 'PLN_fake1'], 'customer' => ['customer_code' => 'CUS_fake', 'email' => 'owner@acme.test']]];
    }

    private function replay(array $options = []): int
    {
        $this->travel(6)->minutes();

        return $this->artisan('licences:webhooks', $options)->run();
    }

    public function test_a_refund_that_arrives_before_its_payment_waits_and_is_applied_once_the_payment_is_known(): void
    {
        [$batch, $ref] = $this->checkedOut();
        $refund = ['event' => 'refund.processed', 'data' => ['id' => 777, 'transaction_reference' => $ref, 'amount' => 29700]];

        $this->webhook($refund)->assertOk()->assertJsonPath('status', 'waiting');
        $this->assertSame('waiting', PaystackWebhookEvent::sole()->status);

        $this->paystack->pay($ref, ['plan_code' => 'PLN_fake1'], 29700);
        $this->webhook($this->chargeSuccess($ref))->assertOk()->assertJsonPath('status', 'processed');

        $this->assertSame(0, $this->replay());
        $this->assertSame('refunded', LicencePayment::sole()->status);
        $this->assertSame('refunded', $batch->fresh()->status);
        $this->assertSame(1, LicenceOutboxEvent::where('type', 'refunded')->count());

        // replaying again, or Paystack redelivering it, changes nothing
        $this->replay();
        $this->webhook($refund)->assertOk()->assertJsonPath('status', 'duplicate');
        $this->assertSame(1, LicenceOutboxEvent::where('type', 'refunded')->count());
    }

    public function test_paystack_redelivering_a_waiting_event_runs_it_again(): void
    {
        [$batch, $ref] = $this->checkedOut();
        $refund = ['event' => 'refund.processed', 'data' => ['id' => 778, 'transaction_reference' => $ref, 'amount' => 29700]];
        $this->webhook($refund)->assertJsonPath('status', 'waiting');

        $this->paystack->pay($ref, ['plan_code' => 'PLN_fake1'], 29700);
        $this->webhook($this->chargeSuccess($ref))->assertOk();
        $this->webhook($refund)->assertOk()->assertJsonPath('status', 'processed');

        $this->assertSame('refunded', $batch->fresh()->status);
        $this->assertSame(2, PaystackWebhookEvent::where('event_type', 'refund.processed')->value('attempts'));
    }

    public function test_a_cancellation_before_the_subscription_is_linked_waits_then_cancels(): void
    {
        [$batch, $ref] = $this->checkedOut();
        $this->paystack->pay($ref, ['plan_code' => 'PLN_fake1'], 29700);
        $this->webhook($this->chargeSuccess($ref))->assertOk();

        $this->webhook(['event' => 'subscription.disable', 'data' => ['subscription_code' => 'SUB_1', 'status' => 'complete', 'plan' => ['plan_code' => 'PLN_fake1']]])->assertJsonPath('status', 'waiting');
        $this->assertSame('active', $batch->fresh()->status);

        $this->webhook($this->subscriptionCreate())->assertOk();
        $this->replay();

        $this->assertSame('cancelled', $batch->fresh()->status);
        $this->assertSame(1, LicenceOutboxEvent::where('type', 'cancelled')->count());
    }

    public function test_events_for_a_plan_that_is_not_ours_are_ignored_not_kept_waiting(): void
    {
        $this->webhook(['event' => 'subscription.disable', 'data' => ['subscription_code' => 'SUB_x', 'plan' => ['plan_code' => 'PLN_other']]])->assertJsonPath('status', 'ignored');
        $this->webhook(['event' => 'invoice.payment_failed', 'data' => ['invoice_code' => 'INV_x', 'subscription' => ['subscription_code' => 'SUB_x', 'plan' => ['plan_code' => 'PLN_other']]]])->assertJsonPath('status', 'ignored');
        $this->webhook(['event' => 'subscription.create', 'data' => ['subscription_code' => 'SUB_y', 'plan' => ['plan_code' => 'PLN_other']]])->assertJsonPath('status', 'ignored');

        $this->assertSame(0, PaystackWebhookEvent::where('status', 'waiting')->count());
    }

    public function test_a_failed_renewal_notice_older_than_a_payment_we_hold_does_not_mark_past_due(): void
    {
        [$batch] = $this->paidAndLinked();
        $this->travel(30)->days();
        $this->paystack->pay('renew_ok', ['plan_code' => 'PLN_fake1', 'customer_code' => 'CUS_fake'], 29700);
        $this->webhook($this->chargeSuccess('renew_ok', 29700, ['plan' => ['plan_code' => 'PLN_fake1'], 'subscription' => ['subscription_code' => 'SUB_1']]))->assertOk();

        // the failure happened an hour before the retry succeeded, and its notice arrives after the success
        $late = ['event' => 'invoice.payment_failed', 'data' => ['invoice_code' => 'INV_late', 'created_at' => now()->subHour()->toIso8601String(), 'subscription' => ['subscription_code' => 'SUB_1']]];
        $this->webhook($late)->assertOk()->assertJsonPath('status', 'ignored');

        $this->assertSame('active', $batch->fresh()->status);
        $this->assertSame(0, LicenceOutboxEvent::where('type', 'payment_failed')->count());

        // a current failure (newer than every payment) still marks it past due
        $this->travel(1)->hour();
        $current = ['event' => 'invoice.payment_failed', 'data' => ['invoice_code' => 'INV_now', 'created_at' => now()->toIso8601String(), 'subscription' => ['subscription_code' => 'SUB_1']]];
        $this->webhook($current)->assertOk()->assertJsonPath('status', 'processed');
        $this->assertSame('past_due', $batch->fresh()->status);
    }

    public function test_a_payment_reported_after_the_cancellation_is_recorded_but_does_not_reactivate(): void
    {
        [$batch] = $this->paidAndLinked();
        $this->webhook(['event' => 'subscription.disable', 'data' => ['subscription_code' => 'SUB_1', 'status' => 'complete']])->assertOk();
        $this->assertSame('cancelled', $batch->fresh()->status);
        $outboxBefore = LicenceOutboxEvent::count();

        $this->paystack->pay('late_renewal', ['plan_code' => 'PLN_fake1', 'customer_code' => 'CUS_fake'], 29700);
        $this->webhook($this->chargeSuccess('late_renewal', 29700, ['subscription' => ['subscription_code' => 'SUB_1']]))->assertOk()->assertJsonPath('status', 'processed');

        $batch->refresh();
        $this->assertSame('cancelled', $batch->status);
        $this->assertTrue($batch->needs_review);
        $this->assertSame('paid', LicencePayment::where('paystack_reference', 'late_renewal')->value('status'));
        $this->assertSame($outboxBefore, LicenceOutboxEvent::count());
    }

    public function test_the_cancellation_time_is_paystacks_event_time_when_it_gives_one(): void
    {
        [$batch] = $this->paidAndLinked();
        $at = now()->subDay()->startOfSecond();

        $this->webhook(['event' => 'subscription.disable', 'data' => ['subscription_code' => 'SUB_1', 'status' => 'complete', 'createdAt' => $at->toIso8601String()]])->assertOk();

        $this->assertTrue($batch->fresh()->cancelled_at->equalTo($at));
    }

    public function test_a_waiting_event_expires_after_the_wait_period_and_is_never_run_again(): void
    {
        [, $ref] = $this->checkedOut();
        $refund = ['event' => 'refund.processed', 'data' => ['id' => 779, 'transaction_reference' => $ref]];
        $this->webhook($refund)->assertJsonPath('status', 'waiting');

        $this->travel(8)->days();
        $this->replay();
        $this->assertSame('expired', PaystackWebhookEvent::sole()->status);

        $this->paystack->pay($ref, ['plan_code' => 'PLN_fake1'], 29700);
        $this->webhook($this->chargeSuccess($ref))->assertOk();
        $this->webhook($refund)->assertJsonPath('status', 'duplicate');
        $this->replay();
        $this->assertSame('paid', LicencePayment::sole()->status);
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        [, $ref] = $this->checkedOut();
        $this->webhook(['event' => 'refund.processed', 'data' => ['id' => 780, 'transaction_reference' => $ref]])->assertJsonPath('status', 'waiting');
        $this->travel(8)->days();

        $this->replay(['--dry' => true]);

        $row = PaystackWebhookEvent::sole();
        $this->assertSame('waiting', $row->status);
        $this->assertSame(1, $row->attempts);
    }

    public function test_the_body_is_kept_encrypted_and_cleared_thirty_days_after_the_event_is_finished(): void
    {
        [, $ref] = $this->checkedOut();
        $this->paystack->pay($ref, ['plan_code' => 'PLN_fake1'], 29700);
        $this->webhook($this->chargeSuccess($ref))->assertOk();

        $stored = (string) DB::table('paystack_webhook_events')->value('body');
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString($ref, $stored);
        $this->assertStringNotContainsString('owner@acme.test', $stored);
        $this->assertSame($ref, json_decode((string) PaystackWebhookEvent::sole()->body, true)['data']['reference']);
        $this->assertArrayNotHasKey('body', PaystackWebhookEvent::sole()->toArray());

        $this->travel(31)->days();
        $this->replay();
        $this->assertNull(DB::table('paystack_webhook_events')->value('body'));
    }

    public function test_an_event_that_failed_and_was_not_redelivered_is_replayed_from_its_body(): void
    {
        [$batch, $ref] = $this->checkedOut();
        $this->paystack->pay($ref, ['plan_code' => 'PLN_fake1'], 29700);
        $this->paystack->failNext = new PaystackException('down', 503, true);
        $this->webhook($this->chargeSuccess($ref))->assertStatus(503);
        $this->assertSame('received', PaystackWebhookEvent::sole()->status);

        $this->assertSame(0, $this->replay());

        $this->assertSame('processed', PaystackWebhookEvent::sole()->status);
        $this->assertSame('active', $batch->fresh()->status);
    }
}
