<?php

namespace Tests\Feature\Billing;

use App\Http\Middleware\BillingIdempotency;
use App\Http\Middleware\VerifyBillingPlatformCall;
use App\Models\Billing\BillingIdempotencyKey;
use App\Models\Billing\BillingPlatform;
use App\Models\Billing\BillingPlatformCredential;
use App\Services\Billing\BillingCredentials;
use App\Services\Billing\BillingSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\Concerns\CallsBillingApi;
use Tests\TestCase;

/** Central billing 2b: the platform registry, per-platform signed keys and idempotent writes. */
class BillingPlatformApiTest extends TestCase
{
    use CallsBillingApi;
    use RefreshDatabase;

    private int $runs = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // A write route for the idempotency rules; the real write endpoints arrive in later steps.
        Route::prefix('api/billing/v1')->middleware([VerifyBillingPlatformCall::class, 'throttle:billing-api', BillingIdempotency::class])->group(function () {
            Route::post('/_test/count', function () {
                $this->runs++;

                return request('fail') ? response()->json(['error' => 'down'], 503) : response()->json(['runs' => $this->runs], 201);
            });
        });
    }

    public function test_a_signed_call_learns_which_platform_its_key_belongs_to(): void
    {
        $this->billingPlatform('mines', ['name' => 'Dot.Mines']);

        $this->billingCall('GET', '/api/billing/v1/platform')->assertOk()
            ->assertJsonPath('platform.code', 'mines')->assertJsonPath('platform.name', 'Dot.Mines')->assertJsonPath('platform.api_version', 'v1')
            ->assertJsonPath('key_id', $this->billingKeys['mines']['key']);
        $this->assertNotNull(BillingPlatformCredential::sole()->last_used_at);
    }

    public function test_every_kind_of_bad_call_gets_the_same_401(): void
    {
        $this->billingPlatform('mines');
        $this->billingPlatform('infodot');
        $expected = ['error' => ['code' => 'unauthenticated', 'message' => 'The request is not signed by an active platform key.']];

        $this->getJson('/api/billing/v1/platform')->assertStatus(401)->assertExactJson($expected);
        $this->billingCall('GET', '/api/billing/v1/platform', secret: 'not-the-secret')->assertStatus(401)->assertExactJson($expected);
        $this->billingCall('GET', '/api/billing/v1/platform', timestamp: time() - 301)->assertStatus(401)->assertExactJson($expected);
        $this->billingCall('GET', '/api/billing/v1/platform', timestamp: time() + 301)->assertStatus(401);
        // the mines key claiming to be infodot
        $this->billingCall('GET', '/api/billing/v1/platform', headers: ['X-Dot-Platform' => 'infodot'])->assertStatus(401)->assertExactJson($expected);

        // a signature made for another path, or with a body that was then changed
        $ts = time();
        $headers = ['X-Dot-Platform' => 'mines', 'X-Dot-Key-Id' => $this->billingKeys['mines']['key'], 'X-Dot-Timestamp' => (string) $ts];
        $this->withHeaders($headers + ['X-Dot-Signature' => BillingSignature::sign($this->billingKeys['mines']['secret'], $ts, 'GET', '/api/billing/v1/other', '')])
            ->getJson('/api/billing/v1/platform')->assertStatus(401);
        $this->withHeaders($headers + ['X-Dot-Signature' => BillingSignature::sign($this->billingKeys['mines']['secret'], $ts, 'POST', '/api/billing/v1/_test/count', '{"a":1}'), 'Idempotency-Key' => 'abcdefgh1'])
            ->postJson('/api/billing/v1/_test/count', ['a' => 2])->assertStatus(401);

        $this->assertSame(0, $this->runs);
    }

    public function test_switched_off_a_signed_call_is_told_so_and_an_unsigned_one_still_gets_401(): void
    {
        $this->billingPlatform('mines');
        config(['billing.api_enabled' => false]);

        $this->billingCall('GET', '/api/billing/v1/platform')->assertStatus(503)->assertJsonPath('error.code', 'api_disabled');
        $this->getJson('/api/billing/v1/platform')->assertStatus(401);
    }

    public function test_a_paused_platform_is_refused(): void
    {
        $this->billingPlatform('mines', ['status' => BillingPlatform::PAUSED]);

        $this->billingCall('GET', '/api/billing/v1/platform')->assertStatus(403)->assertJsonPath('error.code', 'platform_paused');
    }

    public function test_keys_rotate_two_at_a_time_and_a_revoked_key_stops_working(): void
    {
        $platform = $this->billingPlatform('mines');
        $old = $this->billingKeys['mines'];
        [$second, $secondSecret] = app(BillingCredentials::class)->issue($platform);

        $this->expectExceptionObject(new RuntimeException('mines already has 2 active keys: revoke one first.'));

        try {
            app(BillingCredentials::class)->issue($platform);
        } finally {
            $this->billingCall('GET', '/api/billing/v1/platform')->assertOk();
            $this->billingKeys['mines'] = ['key' => $second->key_id, 'secret' => $secondSecret];
            $this->billingCall('GET', '/api/billing/v1/platform')->assertOk()->assertJsonPath('key_id', $second->key_id);

            app(BillingCredentials::class)->revoke($old['key']);
            $this->billingKeys['mines'] = $old;
            $this->billingCall('GET', '/api/billing/v1/platform')->assertStatus(401);
        }
    }

    public function test_the_secret_is_encrypted_at_rest_and_never_serialised(): void
    {
        $this->billingPlatform('mines');
        $secret = $this->billingKeys['mines']['secret'];

        $this->assertStringNotContainsString($secret, (string) DB::table('billing_platform_credentials')->value('secret'));
        $this->assertSame($secret, BillingPlatformCredential::sole()->secret);
        $this->assertArrayNotHasKey('secret', BillingPlatformCredential::sole()->toArray());
    }

    public function test_a_write_without_an_idempotency_key_is_refused(): void
    {
        $this->billingPlatform('mines');

        $this->billingCall('POST', '/api/billing/v1/_test/count', ['a' => 1])->assertStatus(400)->assertJsonPath('error.code', 'idempotency_key_required');
        $this->billingCall('POST', '/api/billing/v1/_test/count', ['a' => 1], headers: ['Idempotency-Key' => 'short'])->assertStatus(400);
        $this->assertSame(0, $this->runs);
    }

    public function test_a_repeated_write_gets_the_stored_answer_and_runs_once(): void
    {
        $this->billingPlatform('mines');
        $key = ['Idempotency-Key' => 'order-0001'];

        $this->billingCall('POST', '/api/billing/v1/_test/count', ['a' => 1], headers: $key)->assertStatus(201)->assertJsonPath('runs', 1)->assertHeaderMissing('Idempotent-Replayed');
        $this->billingCall('POST', '/api/billing/v1/_test/count', ['a' => 1], headers: $key)->assertStatus(201)->assertJsonPath('runs', 1)->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame(1, $this->runs);

        // the same key for a different request is a mistake, not a repeat
        $this->billingCall('POST', '/api/billing/v1/_test/count', ['a' => 2], headers: $key)->assertStatus(422)->assertJsonPath('error.code', 'idempotency_key_reused');
        $this->assertSame(1, $this->runs);
    }

    public function test_a_failed_write_is_not_stored_so_the_platform_can_retry_with_the_same_key(): void
    {
        $this->billingPlatform('mines');
        $key = ['Idempotency-Key' => 'order-0002'];

        $this->billingCall('POST', '/api/billing/v1/_test/count?fail=1', ['a' => 1], headers: $key)->assertStatus(503);
        $this->assertSame(0, BillingIdempotencyKey::count());
        $this->billingCall('POST', '/api/billing/v1/_test/count', ['a' => 1], headers: $key)->assertStatus(201)->assertJsonPath('runs', 2);
    }

    public function test_idempotency_keys_belong_to_one_platform(): void
    {
        $this->billingPlatform('mines');
        $this->billingPlatform('infodot');

        $this->billingCall('POST', '/api/billing/v1/_test/count', ['a' => 1], 'mines', ['Idempotency-Key' => 'shared-key-1'])->assertStatus(201);
        $this->billingCall('POST', '/api/billing/v1/_test/count', ['a' => 1], 'infodot', ['Idempotency-Key' => 'shared-key-1'])->assertStatus(201)->assertHeaderMissing('Idempotent-Replayed');
        $this->assertSame(2, $this->runs);
    }

    public function test_stored_answers_are_pruned_after_a_day(): void
    {
        $this->billingPlatform('mines');
        $this->billingCall('POST', '/api/billing/v1/_test/count', ['a' => 1], headers: ['Idempotency-Key' => 'order-0003'])->assertStatus(201);

        $this->travel(25)->hours();
        Artisan::call('model:prune', ['--model' => [BillingIdempotencyKey::class]]);

        $this->assertSame(0, BillingIdempotencyKey::count());
    }

    public function test_the_rate_limit_is_per_key(): void
    {
        config(['billing.rate_per_minute' => 2]);
        $this->billingPlatform('mines');
        $this->billingPlatform('infodot');

        $this->billingCall('GET', '/api/billing/v1/platform')->assertOk();
        $this->billingCall('GET', '/api/billing/v1/platform')->assertOk();
        $this->billingCall('GET', '/api/billing/v1/platform')->assertStatus(429);
        $this->billingCall('GET', '/api/billing/v1/platform', platform: 'infodot')->assertOk();
    }

    public function test_the_commands_add_a_platform_and_make_a_key_whose_secret_verifies(): void
    {
        config(['billing.api_enabled' => true]);

        $this->artisan('billing:platform', ['code' => 'mines'])->assertFailed();
        $this->artisan('billing:platform', ['code' => 'mines', '--name' => 'Dot.Mines', '--webhook' => 'http://mines.test/hook'])->assertFailed();
        $this->artisan('billing:platform', ['code' => 'mines', '--name' => 'Dot.Mines', '--webhook' => 'https://mines.test/hook'])->assertSuccessful();
        $this->assertSame('https://mines.test/hook', BillingPlatform::sole()->webhook_url);

        Artisan::call('billing:key', ['platform' => 'mines', '--new' => true]);
        $lines = array_values(array_filter(array_map('trim', explode("\n", Artisan::output()))));
        $credential = BillingPlatformCredential::sole();
        $this->assertSame($credential->secret, end($lines));
        $this->billingKeys['mines'] = ['key' => $credential->key_id, 'secret' => $credential->secret];
        $this->billingCall('GET', '/api/billing/v1/platform')->assertOk();

        Artisan::call('billing:key', ['platform' => 'mines']);
        $this->assertStringNotContainsString($credential->secret, Artisan::output());

        $this->artisan('billing:platform', ['code' => 'mines', '--pause' => true])->assertSuccessful();
        $this->billingCall('GET', '/api/billing/v1/platform')->assertStatus(403);
    }
}
