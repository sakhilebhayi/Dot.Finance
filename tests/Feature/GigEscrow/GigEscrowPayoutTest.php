<?php

namespace Tests\Feature\GigEscrow;

use App\Models\GigEscrow\GigEscrowMovement;
use App\Models\GigEscrow\GigEscrowOutboxEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsGigEscrow;
use Tests\TestCase;

class GigEscrowPayoutTest extends TestCase
{
    use BuildsGigEscrow;
    use RefreshDatabase;

    private string $payoutRef = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGigEscrow();
    }

    /** @return array<string, mixed> */
    private function payoutBody(int $recipient, array $over = []): array
    {
        return $over + ['payout_ref' => $this->payoutRef, 'recipient_id' => $recipient, 'amount_cents' => 12000, 'reason' => 'partner_commission', 'description' => 'November commission'];
    }

    public function test_a_payout_is_a_platform_transfer_and_is_idempotent_on_payout_ref(): void
    {
        $recipient = $this->recipientId();

        $this->gigCall('POST', '/api/gig-escrow/payouts', $this->payoutBody($recipient))->assertOk()->assertExactJson(['status' => 'sending']);
        $this->gigCall('POST', '/api/gig-escrow/payouts', $this->payoutBody($recipient))->assertOk()->assertExactJson(['status' => 'sending']);

        $this->assertSame(1, $this->paystackCalls('/transfer'));
        $this->assertSame(1, GigEscrowMovement::count());
        $payout = GigEscrowMovement::query()->sole();
        $this->assertNull($payout->gig_escrow_charge_id);
        $this->assertSame('partner_commission', $payout->reason);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/transfer') && $r['amount'] === 12000 && $r['source'] === 'balance' && $r['currency'] === 'ZAR' && str_starts_with($r['reference'], 'gigpay_'));

        $this->gigCall('POST', '/api/gig-escrow/payouts', $this->payoutBody($recipient, ['amount_cents' => 13000]))->assertStatus(409)->assertJson(['error' => 'key_conflict']);
        $this->assertSame(1, $this->paystackCalls('/transfer'));
    }

    public function test_an_unknown_reason_or_an_amount_out_of_range_is_422(): void
    {
        $recipient = $this->recipientId();

        $this->gigCall('POST', '/api/gig-escrow/payouts', $this->payoutBody($recipient, ['reason' => 'bonus']))->assertStatus(422)->assertJson(['errors' => ['reason']]);
        $this->gigCall('POST', '/api/gig-escrow/payouts', $this->payoutBody($recipient, ['amount_cents' => 99]))->assertStatus(422)->assertJson(['errors' => ['amount_cents']]);
        $this->gigCall('POST', '/api/gig-escrow/payouts', $this->payoutBody($recipient, ['amount_cents' => 10000001]))->assertStatus(422);
        $this->gigCall('POST', '/api/gig-escrow/payouts', $this->payoutBody(999999))->assertStatus(422)->assertJson(['error' => 'unknown_recipient']);

        $this->assertSame(0, GigEscrowMovement::count());
        $this->assertSame(0, $this->paystackCalls('/transfer'));
    }

    public function test_payouts_sit_behind_the_same_gate(): void
    {
        $this->gigCall('POST', '/api/gig-escrow/payouts', $this->payoutBody(1), 'someone-elses-secret')->assertStatus(401);
        config(['gig_escrow.enabled' => false]);
        $this->gigCall('POST', '/api/gig-escrow/payouts', $this->payoutBody(1))->assertStatus(503);

        $this->assertSame(0, GigEscrowMovement::count());
    }

    public function test_a_successful_transfer_sends_payout_succeeded_with_a_null_gig_ref(): void
    {
        $recipient = $this->recipientId();
        $this->gigCall('POST', '/api/gig-escrow/payouts', $this->payoutBody($recipient))->assertOk();
        $payout = GigEscrowMovement::query()->sole();

        $this->gigWebhook(['event' => 'transfer.success', 'data' => ['reference' => $payout->paystack_reference, 'amount' => 12000, 'status' => 'success']])->assertOk()->assertJson(['status' => 'processed']);

        $this->assertSame('succeeded', $payout->fresh()->status);
        $event = GigEscrowOutboxEvent::query()->sole();
        $this->assertSame('sent', $event->status);
        $body = $event->body();
        $this->assertSame('payout.succeeded', $body['type']);
        $this->assertArrayHasKey('gig_ref', $body);
        $this->assertNull($body['gig_ref']);
        $this->assertSame($this->payoutRef, $body['payout_ref']);
        $this->assertSame(12000, $body['amount_cents']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'infodot.test') && $r['type'] === 'payout.succeeded' && $r['payout_ref'] === $this->payoutRef && $r['gig_ref'] === null);

        $this->gigCall('POST', '/api/gig-escrow/payouts', $this->payoutBody($recipient))->assertOk()->assertExactJson(['status' => 'sent']);
    }

    public function test_a_failed_transfer_sends_payout_failed(): void
    {
        $recipient = $this->recipientId();
        $this->gigCall('POST', '/api/gig-escrow/payouts', $this->payoutBody($recipient))->assertOk();
        $payout = GigEscrowMovement::query()->sole();

        $this->gigWebhook(['event' => 'transfer.failed', 'data' => ['reference' => $payout->paystack_reference, 'amount' => 12000, 'status' => 'failed']])->assertOk();

        $this->assertSame('failed', $payout->fresh()->status);
        $body = GigEscrowOutboxEvent::query()->sole()->body();
        $this->assertSame(['payout.failed', null, $this->payoutRef], [$body['type'], $body['gig_ref'], $body['payout_ref']]);
    }

    public function test_a_payout_paystack_refuses_fails_at_once_and_tells_infodot(): void
    {
        $recipient = $this->recipientId();
        $this->transferAnswer = 400;

        $this->gigCall('POST', '/api/gig-escrow/payouts', $this->payoutBody($recipient))->assertStatus(503)->assertJson(['error' => 'provider_refused', 'status' => 'failed']);

        $this->assertSame('payout.failed', GigEscrowOutboxEvent::query()->sole()->type);
    }

    public function test_gig_events_carry_no_payout_ref_field(): void
    {
        $this->paidCharge();

        $this->assertArrayNotHasKey('payout_ref', GigEscrowOutboxEvent::query()->sole()->body());
    }
}
