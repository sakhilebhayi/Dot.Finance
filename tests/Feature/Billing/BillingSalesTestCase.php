<?php

namespace Tests\Feature\Billing;

use App\Models\Billing\BillingProduct;
use App\Models\Billing\BillingSubscription;
use App\Services\Billing\PriceBook;
use App\Services\Licences\PaystackSignature;
use App\Services\Paystack\PaystackGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CallsBillingApi;
use Tests\Support\FakePaystackGateway;
use Tests\TestCase;

/** Shared set-up for billing sales tests: two platforms, three priced Mines products, one account, a fake Paystack. */
abstract class BillingSalesTestCase extends TestCase
{
    use CallsBillingApi;
    use RefreshDatabase;

    protected const ACME = '8d1f6c1e-4b8a-4f43-9d1e-1f2a3b4c5d6e';

    protected FakePaystackGateway $paystack;

    protected string $account;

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
    protected function api(string $method, string $path, array $body, string $platform = 'mines', ?string $key = null): TestResponse
    {
        return $this->billingCall($method, $path, $body, $platform, ['Idempotency-Key' => $key ?? 'test-key-'.(++$this->keyNo)]);
    }

    /** @return array<string, mixed> */
    protected function basket(): array
    {
        return ['account' => $this->account, 'interval' => 'month', 'items' => [['product' => 'mines.allocation.adt', 'quantity' => 2], ['product' => 'mines.allocation.heavy', 'quantity' => 1]]];
    }

    protected function paystackHook(array $payload): TestResponse
    {
        $raw = (string) json_encode($payload);

        return $this->call('POST', '/api/paystack/webhook', [], [], [], $this->transformHeadersToServerVars([
            'x-paystack-signature' => PaystackSignature::sign($raw, 'sk_test_fake_key_for_tests'), 'Content-Type' => 'application/json', 'Accept' => 'application/json',
        ]), $raw);
    }

    /** @return array{0: BillingSubscription, 1: string} a paid, linked subscription */
    protected function paidSubscription(): array
    {
        $this->api('POST', '/api/billing/v1/checkouts', $this->basket())->assertStatus(201);
        $subscription = BillingSubscription::sole();
        $this->paystack->pay($subscription->paystack_reference, ['plan_code' => $subscription->paystack_plan_code]);
        $this->paystackHook(['event' => 'charge.success', 'data' => ['reference' => $subscription->paystack_reference]])->assertOk()->assertJsonPath('status', 'processed');
        $this->paystackHook(['event' => 'subscription.create', 'data' => ['subscription_code' => 'SUB_b1', 'email_token' => 'tok_b1', 'plan' => ['plan_code' => $subscription->paystack_plan_code], 'customer' => ['customer_code' => 'CUS_fake']]])->assertOk()->assertJsonPath('status', 'processed');

        return [$subscription->fresh(), $subscription->paystack_reference];
    }
}
