<?php

namespace Tests\Concerns;

use App\Models\GigEscrow\GigEscrowCharge;
use App\Services\Licences\LicenceSignature;
use App\Services\Licences\PaystackSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * R-76 gig escrow test kit: signed InfoDot calls, Paystack and InfoDot behind Http::fake (the real HttpPaystackGateway runs).
 * Every key and secret here is a fake.
 */
trait BuildsGigEscrow
{
    protected string $gigSecret = 'fake-gig-escrow-secret-for-tests';

    protected string $gigPaystackKey = 'sk_test_fake_gig_key';

    protected string $gigRef = '33333333-3333-4333-8333-333333333333';

    /** @var array<string, array<string, mixed>> reference => what transaction/verify answers */
    protected array $paystackTransactions = [];

    /** @var array<string, array<string, mixed>|int> transfer reference => verify answer, or an HTTP status */
    protected array $paystackTransfers = [];

    /** @var int|string what POST /transfer answers: 200, an error status, or 'down' */
    protected int|string $transferAnswer = 200;

    /** @var int|string what POST /refund answers */
    protected int|string $refundAnswer = 200;

    /** @var int|string what InfoDot answers an event: a status, or 'down' */
    protected int|string $infodotAnswer = 200;

    /** @var array<string, int> Paystack path => calls that reached the fake (including ones answered with a connection failure) */
    protected array $paystackHits = [];

    protected function setUpGigEscrow(): void
    {
        config([
            'gig_escrow.enabled' => true, 'gig_escrow.infodot_secret' => $this->gigSecret, 'gig_escrow.events.url' => 'https://infodot.test/api/finance/gig-escrow-events',
            'gig_escrow.events.max_attempts' => 3, 'paystack.secret_key' => $this->gigPaystackKey, 'paystack.base_url' => 'https://api.paystack.test',
        ]);

        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_starts_with($url, 'https://infodot.test/')) {
                if ($this->infodotAnswer === 'down') {
                    throw new ConnectionException('down');
                }

                return Http::response(['status' => 'stored'], (int) $this->infodotAnswer);
            }

            $path = (string) parse_url($url, PHP_URL_PATH);
            $this->paystackHits[$path] = ($this->paystackHits[$path] ?? 0) + 1;

            return match (true) {
                $path === '/bank' => Http::response(['status' => true, 'data' => [['name' => 'Absa Bank', 'code' => '632005', 'active' => true], ['name' => 'Gone Bank', 'code' => '1', 'active' => false]]]),
                $path === '/transferrecipient' => Http::response(['status' => true, 'data' => ['recipient_code' => 'RCP_'.substr(md5((string) $request['account_number']), 0, 8), 'details' => ['account_number' => $request['account_number']]]]),
                $path === '/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/'.$request['reference'], 'access_code' => 'ac', 'reference' => $request['reference']]]),
                str_starts_with($path, '/transaction/verify/') => isset($this->paystackTransactions[basename($path)])
                    ? Http::response(['status' => true, 'data' => $this->paystackTransactions[basename($path)]])
                    : Http::response(['status' => false, 'message' => 'Transaction reference not found'], 404),
                $path === '/transfer' => $this->answerOrFail($this->transferAnswer, fn () => ['transfer_code' => 'TRF_'.substr((string) $request['reference'], -6), 'status' => 'pending', 'reference' => $request['reference'], 'amount' => $request['amount']]),
                str_starts_with($path, '/transfer/verify/') => is_array($this->paystackTransfers[basename($path)] ?? null)
                    ? Http::response(['status' => true, 'data' => $this->paystackTransfers[basename($path)]])
                    : Http::response(['status' => false, 'message' => 'Transfer not found'], 404),
                $path === '/refund' => $this->answerOrFail($this->refundAnswer, fn () => ['id' => 9001, 'status' => 'pending', 'amount' => $request['amount']]),
                default => Http::response(['status' => false, 'message' => 'unexpected '.$path], 500),
            };
        });
    }

    /** @param  callable(): array<string, mixed>  $data */
    private function answerOrFail(int|string $answer, callable $data): mixed
    {
        if ($answer === 'down') {
            throw new ConnectionException('down');
        }

        return $answer === 200 ? Http::response(['status' => true, 'data' => $data()]) : Http::response(['status' => false, 'message' => 'refused'], (int) $answer);
    }

    /** @param  array<string, mixed>|null  $body */
    protected function gigCall(string $method, string $uri, ?array $body = null, ?string $secret = null, ?int $timestamp = null): TestResponse
    {
        $raw = $body === null ? '' : json_encode($body);
        $ts = $timestamp ?? time();

        return $this->call($method, $uri, [], [], [], $this->transformHeadersToServerVars([
            'X-InfoDot-Platform' => 'infodot', 'X-InfoDot-Timestamp' => (string) $ts, 'X-InfoDot-Signature' => LicenceSignature::sign($secret ?? $this->gigSecret, $ts, $raw),
            'Content-Type' => 'application/json', 'Accept' => 'application/json',
        ]), $raw);
    }

    /** @return array<string, mixed> */
    protected function chargeBody(array $over = []): array
    {
        return $over + [
            'gig_ref' => $this->gigRef, 'business_ref' => '44444444-4444-4444-8444-444444444444', 'payer_email' => 'buyer@acme.test',
            'price_cents' => 50000, 'fee_cents' => 5000, 'total_cents' => 55000, 'currency' => 'ZAR', 'description' => 'Logo design', 'return_url' => 'https://infodot.test/gigs/1',
        ];
    }

    /** A charge that went through checkout and was paid (verified), as the webhook leaves it. */
    protected function paidCharge(): GigEscrowCharge
    {
        $this->gigCall('POST', '/api/gig-escrow/charges', $this->chargeBody())->assertOk();
        $charge = GigEscrowCharge::query()->where('gig_ref', $this->gigRef)->firstOrFail();
        $this->paystackPaid($charge->paystack_reference, 55000);
        $this->gigWebhook(['event' => 'charge.success', 'data' => ['reference' => $charge->paystack_reference, 'amount' => 55000, 'currency' => 'ZAR', 'metadata' => ['gig_ref' => $this->gigRef]]])->assertOk();

        return $charge->refresh();
    }

    protected function paystackPaid(string $reference, int $amount, string $currency = 'ZAR', string $status = 'success'): void
    {
        $this->paystackTransactions[$reference] = ['status' => $status, 'reference' => $reference, 'amount' => $amount, 'currency' => $currency, 'paid_at' => now()->toIso8601String(), 'metadata' => ['gig_ref' => $this->gigRef]];
    }

    protected function recipientId(string $account = '1234566789'): int
    {
        return (int) $this->gigCall('POST', '/api/gig-escrow/recipients', ['earner_ref' => '55555555-5555-4555-8555-555555555555', 'name' => 'Thandi M', 'bank_code' => '632005', 'account_number' => $account])
            ->assertOk()->json('recipient_id');
    }

    /** @param  array<string, mixed>  $payload */
    protected function gigWebhook(array $payload): TestResponse
    {
        $raw = json_encode($payload);

        return $this->call('POST', '/api/paystack/webhook', [], [], [], $this->transformHeadersToServerVars([
            'x-paystack-signature' => PaystackSignature::sign($raw, $this->gigPaystackKey), 'Content-Type' => 'application/json', 'Accept' => 'application/json',
        ]), $raw);
    }

    /** Calls to one exact Paystack path. */
    protected function paystackCalls(string $path): int
    {
        return $this->paystackHits[$path] ?? 0;
    }
}
