<?php

namespace Tests\Feature\Commercial;

use App\Services\Licences\LicenceSignature;
use App\Services\Paystack\CommercialGate;
use App\Services\Paystack\HttpPaystackGateway;
use App\Services\Paystack\PaystackException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * InfoDot commercial readiness C1 and C2: a test key may start payments, a live key only while InfoDot answers live through a signed,
 * path-bound read, and anything else starts nothing. Only starting a charge is held back.
 */
class CommercialGateTest extends TestCase
{
    private const MODE_URL = 'https://infodot.test/api/commercial/mode';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['paystack.commercial.mode_url' => self::MODE_URL, 'licences.infodot_secret' => 'shared-secret', 'paystack.base_url' => 'https://api.paystack.test']);
    }

    /** @var array{0: string, 1: int} what InfoDot answers; read inside the fake, since a later Http::fake does not replace an earlier one */
    private array $answer = ['preparation', 200];

    private bool $faked = false;

    private function infodotSays(string $mode, int $status = 200): void
    {
        $this->answer = [$mode, $status];

        if ($this->faked) {
            return;
        }

        $this->faked = true;
        Http::fake([
            'infodot.test/*' => fn () => Http::response(['mode' => $this->answer[0], 'live' => $this->answer[0] === 'live', 'forced_off' => false], $this->answer[1]),
            'api.paystack.test/*' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/x', 'access_code' => 'a', 'reference' => 'r']]),
        ]);
    }

    public function test_a_test_key_may_start_payments_without_asking_infodot(): void
    {
        config(['paystack.secret_key' => 'sk_test_abc']);
        $this->infodotSays('preparation');

        $this->assertSame(CommercialGate::TEST, app(CommercialGate::class)->keyMode());
        $this->assertTrue(app(CommercialGate::class)->mayStartPayments());
        Http::assertNothingSent();
    }

    public function test_a_live_key_starts_nothing_unless_infodot_is_live(): void
    {
        config(['paystack.secret_key' => 'sk_live_abc']);

        foreach (['preparation', 'ready'] as $mode) {
            Cache::flush();
            $this->infodotSays($mode);
            $this->assertFalse(app(CommercialGate::class)->mayStartPayments(), "a live key started a payment in $mode mode");
        }

        Cache::flush();
        $this->infodotSays('live', 500);
        $this->assertFalse(app(CommercialGate::class)->mayStartPayments(), 'no clear answer means no');

        Cache::flush();
        $this->infodotSays('live');
        $this->assertTrue(app(CommercialGate::class)->mayStartPayments());
        Http::assertSent(fn (Request $r) => $r->url() === self::MODE_URL
            && $r->header('X-InfoDot-Signature')[0] === LicenceSignature::signRead('shared-secret', (int) $r->header('X-InfoDot-Timestamp')[0], 'GET', '/api/commercial/mode'));
    }

    public function test_a_live_key_with_no_mode_address_or_an_unknown_key_starts_nothing(): void
    {
        $this->infodotSays('live');

        config(['paystack.secret_key' => 'sk_live_abc', 'paystack.commercial.mode_url' => null]);
        $this->assertFalse(app(CommercialGate::class)->mayStartPayments());

        config(['paystack.secret_key' => 'pk_live_wrong', 'paystack.commercial.mode_url' => self::MODE_URL]);
        $this->assertSame(CommercialGate::UNKNOWN, app(CommercialGate::class)->keyMode());
        $this->assertFalse(app(CommercialGate::class)->mayStartPayments());

        config(['paystack.secret_key' => '']);
        $this->assertFalse(app(CommercialGate::class)->mayStartPayments());
        Http::assertNothingSent();
    }

    public function test_the_real_gateway_refuses_to_start_a_charge_with_a_live_key_before_live_mode(): void
    {
        config(['paystack.secret_key' => 'sk_live_abc']);
        $this->infodotSays('ready');

        try {
            app(HttpPaystackGateway::class)->initializeTransaction('a@example.test', 9900, 'ZAR', 'ref-1', null, null);
            $this->fail('A live charge started outside live mode.');
        } catch (PaystackException $e) {
            $this->assertStringStartsWith('payments_off', $e->getMessage());
        }

        $this->expectException(PaystackException::class);
        try {
            app(HttpPaystackGateway::class)->createSubscription('CUS_1', 'PLN_1');
        } finally {
            Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'api.paystack.test'));
        }
    }

    public function test_the_licence_checkout_answers_payments_unavailable_with_a_live_key_before_live_mode(): void
    {
        config(['paystack.secret_key' => 'sk_live_abc']);
        $this->infodotSays('preparation');
        $body = json_encode(['batch_uuid' => '11111111-1111-4111-8111-111111111111']);
        $ts = time();

        $this->call('POST', '/api/licences/checkout', [], [], [], $this->transformHeadersToServerVars([
            'X-InfoDot-Timestamp' => (string) $ts, 'X-InfoDot-Signature' => LicenceSignature::sign('shared-secret', $ts, (string) $body), 'Content-Type' => 'application/json',
        ]), $body)->assertStatus(503)->assertExactJson(['error' => 'payments_unavailable']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'api.paystack.test'));
    }
}
