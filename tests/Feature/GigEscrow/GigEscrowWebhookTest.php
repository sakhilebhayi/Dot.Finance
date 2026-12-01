<?php

namespace Tests\Feature\GigEscrow;

use App\Models\GigEscrow\GigEscrowCharge;
use App\Models\GigEscrow\GigEscrowMovement;
use App\Models\GigEscrow\GigEscrowOutboxEvent;
use App\Models\Licences\LicencePayment;
use App\Services\Licences\LicenceSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsGigEscrow;
use Tests\Concerns\BuildsLicences;
use Tests\TestCase;

class GigEscrowWebhookTest extends TestCase
{
    use BuildsGigEscrow;
    use BuildsLicences;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGigEscrow();
    }

    private function startCharge(): GigEscrowCharge
    {
        $this->gigCall('POST', '/api/gig-escrow/charges', $this->chargeBody())->assertOk();

        return GigEscrowCharge::query()->where('gig_ref', $this->gigRef)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function chargeEvent(GigEscrowCharge $charge, int $amount = 55000): array
    {
        return ['event' => 'charge.success', 'data' => ['reference' => $charge->paystack_reference, 'amount' => $amount, 'currency' => 'ZAR', 'metadata' => ['gig_ref' => $this->gigRef]]];
    }

    public function test_a_verified_payment_of_the_exact_total_marks_the_charge_paid_and_tells_infodot_at_once(): void
    {
        $charge = $this->startCharge();
        $this->paystackPaid($charge->paystack_reference, 55000);

        $this->gigWebhook($this->chargeEvent($charge))->assertOk()->assertJson(['status' => 'processed']);

        $charge->refresh();
        $this->assertSame('paid', $charge->status);
        $this->assertSame(55000, $charge->paid_cents);

        // Delivered inline by the webhook request itself, signed with the shared secret.
        $event = GigEscrowOutboxEvent::query()->sole();
        $this->assertSame('sent', $event->status);
        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), 'infodot.test/api/finance/gig-escrow-events')) {
                return false;
            }
            $ts = (int) $r->header('X-InfoDot-Timestamp')[0];

            return $r->header('X-InfoDot-Signature')[0] === LicenceSignature::sign($this->gigSecret, $ts, $r->body())
                && $r['type'] === 'charge.paid' && $r['gig_ref'] === $this->gigRef && $r['amount_cents'] === 55000 && $r['key'] === null && is_string($r['event_id']) && is_string($r['occurred_at']);
        });

        // A redelivery changes nothing and sends nothing new.
        $this->gigWebhook($this->chargeEvent($charge))->assertOk();
        $this->assertSame(1, GigEscrowOutboxEvent::count());
    }

    public function test_a_payment_paystack_verifies_at_another_amount_is_ignored(): void
    {
        $charge = $this->startCharge();
        $this->paystackPaid($charge->paystack_reference, 100); // the webhook body claims the full amount; Paystack's verify says otherwise

        $this->gigWebhook($this->chargeEvent($charge, 55000))->assertOk()->assertJson(['status' => 'ignored']);

        $charge->refresh();
        $this->assertSame('pending', $charge->status);
        $this->assertTrue($charge->needs_review);
        $this->assertSame(0, GigEscrowOutboxEvent::count());
    }

    public function test_a_payment_in_another_currency_is_ignored(): void
    {
        $charge = $this->startCharge();
        $this->paystackPaid($charge->paystack_reference, 55000, 'NGN');

        $this->gigWebhook($this->chargeEvent($charge))->assertOk()->assertJson(['status' => 'ignored']);
        $this->assertSame('pending', $charge->fresh()->status);
    }

    public function test_a_payment_paystack_has_not_confirmed_yet_is_retried_not_granted(): void
    {
        $charge = $this->startCharge();
        $this->paystackPaid($charge->paystack_reference, 55000, 'ZAR', 'ongoing');

        $this->gigWebhook($this->chargeEvent($charge))->assertStatus(503);
        $this->assertSame('pending', $charge->fresh()->status);
    }

    public function test_a_failed_payment_is_reported_as_charge_failed(): void
    {
        $charge = $this->startCharge();
        $this->paystackPaid($charge->paystack_reference, 55000, 'ZAR', 'failed');

        $this->gigWebhook($this->chargeEvent($charge))->assertOk()->assertJson(['status' => 'processed']);
        $this->assertSame('failed', $charge->fresh()->status);
        $this->assertSame('charge.failed', GigEscrowOutboxEvent::query()->sole()->type);
    }

    public function test_transfer_webhooks_settle_releases_and_a_reversal_frees_the_money(): void
    {
        $this->paidCharge();
        $recipient = $this->recipientId();
        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/release', ['recipient_id' => $recipient, 'amount_cents' => 50000, 'release_key' => '77777777-7777-4777-8777-777777777777'])->assertOk();
        $movement = GigEscrowMovement::query()->sole();

        $this->gigWebhook(['event' => 'transfer.success', 'data' => ['reference' => $movement->paystack_reference, 'amount' => 50000, 'transfer_code' => 'TRF_x', 'status' => 'success']])->assertOk()->assertJson(['status' => 'processed']);
        $this->assertSame('succeeded', $movement->fresh()->status);
        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/release', ['recipient_id' => $recipient, 'amount_cents' => 50000, 'release_key' => '77777777-7777-4777-8777-777777777777'])
            ->assertOk()->assertExactJson(['status' => 'released']);

        $this->gigWebhook(['event' => 'transfer.reversed', 'data' => ['reference' => $movement->paystack_reference, 'amount' => 50000, 'status' => 'reversed']])->assertOk();
        $this->assertSame('reversed', $movement->fresh()->status);
        $this->assertSame(0, GigEscrowCharge::query()->sole()->committedCents());

        $types = GigEscrowOutboxEvent::query()->orderBy('id')->pluck('type')->all();
        $this->assertSame(['charge.paid', 'release.succeeded', 'release.failed'], $types);
        $this->assertSame('77777777-7777-4777-8777-777777777777', GigEscrowOutboxEvent::query()->where('type', 'release.succeeded')->sole()->body()['key']);
    }

    public function test_refund_webhooks_settle_refunds(): void
    {
        $this->paidCharge();
        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/refund', ['amount_cents' => 55000, 'refund_key' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'])->assertOk();
        $charge = GigEscrowCharge::query()->sole();

        $this->gigWebhook(['event' => 'refund.processed', 'data' => ['id' => 9001, 'transaction_reference' => $charge->paystack_reference, 'amount' => 55000, 'status' => 'processed']])->assertOk()->assertJson(['status' => 'processed']);

        $this->assertSame('succeeded', GigEscrowMovement::query()->sole()->status);
        $event = GigEscrowOutboxEvent::query()->where('type', 'refund.succeeded')->sole();
        $this->assertSame(['refund.succeeded', $this->gigRef, 55000, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'], [$event->body()['type'], $event->body()['gig_ref'], $event->body()['amount_cents'], $event->body()['key']]);
    }

    public function test_the_licence_webhook_path_is_unaffected(): void
    {
        $this->setUpLicences(); // fake Paystack gateway for the licence books
        $this->configureWebhook();
        $this->configurePush();
        [$batch, $ref] = $this->checkedOut();
        $this->paystack->pay($ref, ['plan_code' => 'PLN_fake1'], 29700);

        $this->webhook($this->chargeSuccess($ref))->assertOk()->assertJson(['status' => 'processed']);

        $this->assertSame('active', $batch->fresh()->status);
        $this->assertSame(1, LicencePayment::count());
        $this->assertSame(0, GigEscrowOutboxEvent::count());
        $this->assertSame(0, GigEscrowCharge::count());
    }
}
