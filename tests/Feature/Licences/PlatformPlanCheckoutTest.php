<?php

namespace Tests\Feature\Licences;

use App\Models\Licences\LicenceBatch;
use App\Models\Licences\LicenceOutboxEvent;
use App\Services\Licences\LicenceSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsLicences;
use Tests\TestCase;

/**
 * Commercial readiness C8: an InfoDot paid platform plan rides the licence checkout. One unit, its own Paystack plan and reference, its
 * confirmation sent on InfoDot's platform channel (no `kind`), its own invoice wording, and it never counts as a user licence.
 */
class PlatformPlanCheckoutTest extends TestCase
{
    use BuildsLicences;
    use RefreshDatabase;

    private const PLAN = ['batch_uuid' => '33333333-3333-4333-8333-333333333333', 'quantity' => 1, 'total_minor' => 24900, 'product' => 'platform_plan', 'platform' => 'hr', 'plan' => 'team'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLicences();
        $this->configureWebhook();
        $this->configurePush();
    }

    public function test_a_plan_checkout_is_one_unit_with_its_own_paystack_plan_and_reference(): void
    {
        $this->signedPost('/api/licences/checkout', $this->checkoutBody(self::PLAN))->assertOk()->assertJsonPath('batch_uuid', self::PLAN['batch_uuid']);
        // A licence purchase of the same amount gets a different Paystack plan.
        $this->signedPost('/api/licences/checkout', $this->checkoutBody(['quantity' => 1, 'total_minor' => 24900]))->assertOk();

        $plan = LicenceBatch::where('batch_uuid', self::PLAN['batch_uuid'])->sole();
        $this->assertSame(['platform_plan', 'hr', 'team'], [$plan->product, $plan->platform_key, $plan->plan_slug]);
        $this->assertStringStartsWith('pln_', $plan->paystack_reference);

        $licence = LicenceBatch::where('batch_uuid', $this->checkoutBody()['batch_uuid'])->sole();
        $this->assertNotSame($plan->paystack_plan_code, $licence->paystack_plan_code);
        $this->assertSame(['InfoDot platform plan monthly ZAR 249.00', 'InfoDot licences monthly ZAR 249.00'], array_column(array_column(array_filter($this->paystack->calls, fn ($c) => $c[0] === 'createPlan'), 1), 'name'));
    }

    public function test_a_plan_must_be_one_unit_and_platform_fields_need_the_product(): void
    {
        $this->signedPost('/api/licences/checkout', $this->checkoutBody(['quantity' => 2] + self::PLAN))->assertStatus(422);
        $this->signedPost('/api/licences/checkout', $this->checkoutBody(['platform' => 'hr', 'plan' => 'team']))->assertStatus(422);
        $this->signedPost('/api/licences/checkout', $this->checkoutBody(['product' => 'platform_plan', 'quantity' => 1]))->assertStatus(422);
        // The same uuid with other terms is a conflict, as for licences.
        $this->signedPost('/api/licences/checkout', $this->checkoutBody(self::PLAN))->assertOk();
        $this->signedPost('/api/licences/checkout', $this->checkoutBody(['plan' => 'business'] + self::PLAN))->assertStatus(409);
    }

    public function test_a_paid_plan_is_confirmed_on_infodots_platform_channel_and_is_never_a_seat(): void
    {
        Http::fake(['infodot.test/*' => Http::response(['status' => 'applied'], 200)]);
        [$batch, $ref] = $this->checkedOut(self::PLAN);
        $this->paystack->pay($ref, [], 24900);
        $this->webhook($this->chargeSuccess($ref, 24900))->assertOk();

        $event = LicenceOutboxEvent::where('batch_uuid', $batch->batch_uuid)->where('type', 'paid')->sole();
        $body = json_decode($event->payload, true);
        $this->assertArrayNotHasKey('kind', $body);
        $this->assertSame(['paid', $batch->team_uuid, 'hr', 'team', 24900, 'ZAR'], [$body['event'], $body['company_uuid'], $body['platform'], $body['plan'], $body['amount_minor'], $body['currency']]);
        $this->assertArrayHasKey('period_end', $body);
        $this->assertArrayHasKey('occurred_at', $body);
        Http::assertSent(fn (Request $r) => ($r->data()['event'] ?? null) === 'paid' && ($r->data()['platform'] ?? null) === 'hr');

        // InfoDot's seat read sees no licences for a company that only bought a plan.
        $ts = time();
        $path = '/api/entitlements/'.$batch->team_uuid;
        $this->call('GET', $path, [], [], [], $this->transformHeadersToServerVars([
            'X-InfoDot-Timestamp' => (string) $ts, 'X-InfoDot-Signature' => LicenceSignature::signRead($this->licenceSecret, $ts, 'GET', $path),
        ]))->assertNotFound();

        // Nor does its licence billing record list the plan's payment.
        $path = '/api/licences/payments/'.$batch->team_uuid;
        $this->call('GET', $path, [], [], [], $this->transformHeadersToServerVars([
            'X-InfoDot-Timestamp' => (string) $ts, 'X-InfoDot-Signature' => LicenceSignature::signRead($this->licenceSecret, $ts, 'GET', $path),
        ]))->assertOk()->assertJsonCount(0, 'payments');
    }
}
