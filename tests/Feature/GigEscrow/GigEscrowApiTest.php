<?php

namespace Tests\Feature\GigEscrow;

use App\Models\GigEscrow\GigEscrowCharge;
use App\Models\GigEscrow\GigEscrowMovement;
use App\Models\GigEscrow\GigEscrowRecipient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\BuildsGigEscrow;
use Tests\TestCase;

class GigEscrowApiTest extends TestCase
{
    use BuildsGigEscrow;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGigEscrow();
    }

    // ---- gate ----------------------------------------------------------------------------------

    public function test_the_feature_is_off_by_default_and_answers_503_without_calling_anyone(): void
    {
        config(['gig_escrow.enabled' => false]);

        $this->gigCall('POST', '/api/gig-escrow/charges', $this->chargeBody())->assertStatus(503)->assertJson(['error' => 'not_configured']);
        $this->gigCall('GET', '/api/gig-escrow/banks')->assertStatus(503);

        $this->assertSame(0, GigEscrowCharge::count());
        Http::assertNothingSent();
    }

    public function test_the_shipped_config_is_off(): void
    {
        $this->assertFalse((bool) (require base_path('config/gig_escrow.php'))['enabled']);
    }

    public function test_an_unset_secret_refuses_every_call(): void
    {
        config(['gig_escrow.infodot_secret' => null]);

        $this->gigCall('POST', '/api/gig-escrow/charges', $this->chargeBody(), '')->assertStatus(401);
        $this->gigCall('GET', '/api/gig-escrow/banks', null, '')->assertStatus(401);

        $this->assertSame(0, GigEscrowCharge::count());
        Http::assertNothingSent();
    }

    public function test_bad_stale_and_missing_signatures_are_refused_with_one_generic_401(): void
    {
        $this->gigCall('POST', '/api/gig-escrow/charges', $this->chargeBody(), 'someone-elses-secret')->assertStatus(401)->assertExactJson(['error' => 'invalid_request']);
        $this->gigCall('POST', '/api/gig-escrow/charges', $this->chargeBody(), null, time() - 301)->assertStatus(401);
        $this->postJson('/api/gig-escrow/charges', $this->chargeBody())->assertStatus(401);
        $this->postJson('/api/gig-escrow/charges/'.$this->gigRef.'/cancel', [])->assertStatus(401);

        $this->assertSame(0, GigEscrowCharge::count());
        Http::assertNothingSent();
    }

    public function test_no_paystack_key_answers_503(): void
    {
        config(['paystack.secret_key' => '']);

        $this->gigCall('POST', '/api/gig-escrow/charges', $this->chargeBody())->assertStatus(503);
    }

    // ---- banks and recipients ------------------------------------------------------------------

    public function test_the_bank_list_is_read_once_and_cached(): void
    {
        $this->gigCall('GET', '/api/gig-escrow/banks')->assertOk()->assertExactJson(['banks' => [['name' => 'Absa Bank', 'code' => '632005']]]);
        $this->gigCall('GET', '/api/gig-escrow/banks')->assertOk();

        $this->assertSame(1, $this->paystackCalls('/bank'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/bank?') && str_contains($r->url(), 'currency=ZAR') && str_contains($r->url(), 'perPage=100'));
    }

    public function test_a_recipient_keeps_only_code_last4_and_bank_and_the_account_number_is_never_stored_or_logged(): void
    {
        Log::spy();

        $response = $this->gigCall('POST', '/api/gig-escrow/recipients', ['earner_ref' => '55555555-5555-4555-8555-555555555555', 'name' => 'Thandi M', 'bank_code' => '632005', 'account_number' => '1234 566 789']);

        $response->assertOk()->assertJson(['last4' => '6789', 'bank_code' => '632005']);
        $row = GigEscrowRecipient::query()->findOrFail($response->json('recipient_id'));
        $this->assertStringStartsWith('RCP_', $row->recipient_code);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/transferrecipient') && $r['account_number'] === '1234566789' && $r['type'] === 'basa' && $r['currency'] === 'ZAR');

        $dump = json_encode(DB::table('gig_escrow_recipients')->get());
        $this->assertStringNotContainsString('1234566789', (string) $dump);
        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('debug');
    }

    public function test_a_failed_recipient_call_logs_no_account_number(): void
    {
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['status' => false, 'message' => 'Account 1234566789 is invalid'], 400)]);
        Log::spy();

        $this->gigCall('POST', '/api/gig-escrow/recipients', ['earner_ref' => '55555555-5555-4555-8555-555555555555', 'name' => 'Thandi M', 'bank_code' => '632005', 'account_number' => '1234566789'])
            ->assertStatus(422)->assertExactJson(['error' => 'recipient_refused']);

        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => ! str_contains(json_encode([$message, $context]), '1234566789'));
        $this->assertSame(0, GigEscrowRecipient::count());
    }

    public function test_recipients_are_idempotent_per_account_and_a_new_account_retires_the_old_one(): void
    {
        $first = $this->recipientId('1234566789');
        $this->assertSame($first, $this->recipientId('1234566789'));
        $this->assertSame(1, $this->paystackCalls('/transferrecipient'));

        $second = $this->recipientId('9876543210');
        $this->assertNotSame($first, $second);
        $this->assertFalse(GigEscrowRecipient::query()->findOrFail($first)->active);
        $this->assertTrue(GigEscrowRecipient::query()->findOrFail($second)->active);
    }

    public function test_an_invalid_recipient_is_422_naming_fields_only(): void
    {
        $this->gigCall('POST', '/api/gig-escrow/recipients', ['earner_ref' => 'nope', 'name' => 'x', 'bank_code' => '632005', 'account_number' => '12ab'])
            ->assertStatus(422)->assertJson(['errors' => ['earner_ref', 'account_number']]);
    }

    // ---- charges --------------------------------------------------------------------------------

    public function test_a_charge_starts_a_platform_checkout_for_the_total_and_is_idempotent_on_gig_ref(): void
    {
        $first = $this->gigCall('POST', '/api/gig-escrow/charges', $this->chargeBody())->assertOk()->assertJson(['status' => 'pending']);
        $second = $this->gigCall('POST', '/api/gig-escrow/charges', $this->chargeBody())->assertOk();

        $this->assertSame($first->json(), $second->json());
        $this->assertStringStartsWith('https://checkout.paystack.com/', $first->json('authorization_url'));
        $this->assertSame(1, $this->paystackCalls('/transaction/initialize'));
        $this->assertSame(1, GigEscrowCharge::count());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/transaction/initialize') && $r['amount'] === 55000 && $r['currency'] === 'ZAR'
            && $r['metadata']['gig_ref'] === $this->gigRef && ! isset($r['subaccount']) && ! isset($r['split_code']) && $r['callback_url'] === 'https://infodot.test/gigs/1');
    }

    public function test_a_total_that_is_not_price_plus_fee_is_422(): void
    {
        $this->gigCall('POST', '/api/gig-escrow/charges', $this->chargeBody(['total_cents' => 54999]))->assertStatus(422)->assertExactJson(['error' => 'total_mismatch']);

        $this->assertSame(0, GigEscrowCharge::count());
        Http::assertNothingSent();
    }

    public function test_the_same_gig_ref_with_other_terms_is_409(): void
    {
        $this->gigCall('POST', '/api/gig-escrow/charges', $this->chargeBody())->assertOk();
        $this->gigCall('POST', '/api/gig-escrow/charges', $this->chargeBody(['price_cents' => 60000, 'total_cents' => 65000]))->assertStatus(409);
    }

    public function test_a_checkout_paystack_could_not_start_is_retried_with_a_fresh_reference(): void
    {
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['status' => false, 'message' => 'down'], 502)]);
        $this->gigCall('POST', '/api/gig-escrow/charges', $this->chargeBody())->assertStatus(503);
        $oldReference = GigEscrowCharge::query()->firstOrFail()->paystack_reference;

        Http::swap(new Factory);
        $this->setUpGigEscrow();
        $retry = $this->gigCall('POST', '/api/gig-escrow/charges', $this->chargeBody())->assertOk();

        $this->assertNotSame($oldReference, $retry->json('reference'));
        $this->assertSame(1, GigEscrowCharge::count());
    }

    public function test_cancel_works_only_while_unpaid(): void
    {
        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/cancel', [])->assertStatus(404);
        $this->gigCall('POST', '/api/gig-escrow/charges', $this->chargeBody())->assertOk();
        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/cancel', [])->assertOk()->assertExactJson(['status' => 'cancelled']);
        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/cancel', [])->assertOk();

        $this->gigRef = '66666666-6666-4666-8666-666666666666';
        $this->paidCharge();
        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/cancel', [])->assertStatus(409);
    }

    // ---- releases and refunds --------------------------------------------------------------------

    public function test_release_needs_a_paid_charge(): void
    {
        $this->gigCall('POST', '/api/gig-escrow/charges', $this->chargeBody())->assertOk();
        $recipient = $this->recipientId();

        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/release', ['recipient_id' => $recipient, 'amount_cents' => 100, 'release_key' => '77777777-7777-4777-8777-777777777777'])
            ->assertStatus(409)->assertJson(['error' => 'not_paid']);
        $this->assertSame(0, $this->paystackCalls('/transfer'));
    }

    public function test_release_transfers_the_price_and_is_idempotent_on_release_key(): void
    {
        $this->paidCharge();
        $recipient = $this->recipientId();
        $body = ['recipient_id' => $recipient, 'amount_cents' => 50000, 'release_key' => '77777777-7777-4777-8777-777777777777'];

        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/release', $body)->assertOk()->assertExactJson(['status' => 'releasing']);
        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/release', $body)->assertOk()->assertExactJson(['status' => 'releasing']);

        $this->assertSame(1, $this->paystackCalls('/transfer'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/transfer') && $r['amount'] === 50000 && $r['source'] === 'balance' && str_starts_with($r['recipient'], 'RCP_') && str_starts_with($r['reference'], 'gigrel_'));
        $this->assertSame(1, GigEscrowMovement::count());

        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/release', ['amount_cents' => 40000] + $body)->assertStatus(409)->assertJson(['error' => 'key_conflict']);
    }

    public function test_release_over_the_price_is_409_and_the_fee_stays_with_the_platform(): void
    {
        $this->paidCharge();
        $recipient = $this->recipientId();

        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/release', ['recipient_id' => $recipient, 'amount_cents' => 50001, 'release_key' => '77777777-7777-4777-8777-777777777777'])
            ->assertStatus(409)->assertJson(['error' => 'exceeds_releasable', 'releasable_cents' => 50000]);

        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/release', ['recipient_id' => $recipient, 'amount_cents' => 30000, 'release_key' => '88888888-8888-4888-8888-888888888888'])->assertOk();
        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/release', ['recipient_id' => $recipient, 'amount_cents' => 20001, 'release_key' => '99999999-9999-4999-8999-999999999999'])
            ->assertStatus(409)->assertJson(['releasable_cents' => 20000]);
        $this->assertSame(0, GigEscrowMovement::query()->where('idempotency_key', '99999999-9999-4999-8999-999999999999')->count());
    }

    public function test_releases_plus_refunds_never_exceed_the_total(): void
    {
        $this->paidCharge();
        $recipient = $this->recipientId();

        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/release', ['recipient_id' => $recipient, 'amount_cents' => 50000, 'release_key' => '77777777-7777-4777-8777-777777777777'])->assertOk();
        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/refund', ['amount_cents' => 5001, 'refund_key' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'])
            ->assertStatus(409)->assertJson(['error' => 'exceeds_refundable', 'refundable_cents' => 5000]);
        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/refund', ['amount_cents' => 5000, 'refund_key' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'])->assertOk()->assertExactJson(['status' => 'refunding']);

        $charge = GigEscrowCharge::query()->firstOrFail();
        $this->assertSame(55000, $charge->committedCents());
    }

    public function test_refund_is_idempotent_on_refund_key(): void
    {
        $this->paidCharge();
        $body = ['amount_cents' => 55000, 'refund_key' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'];

        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/refund', $body)->assertOk()->assertExactJson(['status' => 'refunding']);
        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/refund', $body)->assertOk()->assertExactJson(['status' => 'refunding']);

        $this->assertSame(1, $this->paystackCalls('/refund'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/refund') && $r['amount'] === 55000 && $r['transaction'] === GigEscrowCharge::query()->firstOrFail()->paystack_reference);
        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/refund', ['amount_cents' => 100] + $body)->assertStatus(409)->assertJson(['error' => 'key_conflict']);
    }

    public function test_a_release_with_an_unclear_failure_is_retried_safely_by_asking_paystack_first(): void
    {
        $this->paidCharge();
        $recipient = $this->recipientId();
        $body = ['recipient_id' => $recipient, 'amount_cents' => 50000, 'release_key' => '77777777-7777-4777-8777-777777777777'];

        $this->transferAnswer = 'down';
        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/release', $body)->assertStatus(503)->assertJson(['status' => 'releasing']);
        $movement = GigEscrowMovement::query()->firstOrFail();

        // Paystack did get it the first time: the retry adopts that transfer and sends nothing new.
        $this->paystackTransfers[$movement->paystack_reference] = ['status' => 'pending', 'transfer_code' => 'TRF_seen', 'reference' => $movement->paystack_reference, 'amount' => 50000];
        $this->transferAnswer = 200;
        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/release', $body)->assertOk()->assertExactJson(['status' => 'releasing']);

        $this->assertSame('TRF_seen', $movement->fresh()->paystack_code);
        $this->assertSame(1, $this->paystackCalls('/transfer')); // only the first, unclear one
        $this->assertSame(1, $this->paystackCalls('/transfer/verify/'.$movement->paystack_reference));
    }

    public function test_a_release_paystack_refuses_fails_frees_the_money_and_tells_infodot(): void
    {
        $this->paidCharge();
        $recipient = $this->recipientId();
        $this->transferAnswer = 400;

        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/release', ['recipient_id' => $recipient, 'amount_cents' => 50000, 'release_key' => '77777777-7777-4777-8777-777777777777'])
            ->assertStatus(503)->assertJson(['error' => 'provider_refused']);

        $this->assertSame('failed', GigEscrowMovement::query()->firstOrFail()->status);
        $this->assertSame(0, GigEscrowCharge::query()->firstOrFail()->committedCents());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'infodot.test') && $r['type'] === 'release.failed' && $r['key'] === '77777777-7777-4777-8777-777777777777');
    }

    public function test_a_retired_recipient_cannot_be_paid(): void
    {
        $this->paidCharge();
        $old = $this->recipientId('1234566789');
        $this->recipientId('9876543210');

        $this->gigCall('POST', '/api/gig-escrow/charges/'.$this->gigRef.'/release', ['recipient_id' => $old, 'amount_cents' => 100, 'release_key' => '77777777-7777-4777-8777-777777777777'])
            ->assertStatus(409)->assertJson(['error' => 'recipient_inactive']);
    }
}
