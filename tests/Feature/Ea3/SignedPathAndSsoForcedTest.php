<?php

namespace Tests\Feature\Ea3;

use App\Models\Licences\LicenceBatch;
use App\Models\User;
use App\Services\Licences\LicenceSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLicences;
use Tests\TestCase;

/** EA-3: S-05 (a licence read is bound to its path), S-04 (central sign-in forced in production), S-10 (verified means verified). */
class SignedPathAndSsoForcedTest extends TestCase
{
    use BuildsLicences;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLicences();
    }

    private function read(string $signedForTeam, string $requestTeam, ?int $ts = null, bool $legacy = false)
    {
        $ts ??= time();
        $sig = $legacy
            ? LicenceSignature::sign($this->licenceSecret, $ts, '')
            : LicenceSignature::signRead($this->licenceSecret, $ts, 'GET', '/api/entitlements/'.$signedForTeam);

        return $this->call('GET', '/api/entitlements/'.$requestTeam, [], [], [], $this->transformHeadersToServerVars(['X-InfoDot-Timestamp' => (string) $ts, 'X-InfoDot-Signature' => $sig, 'Accept' => 'application/json']));
    }

    public function test_a_captured_licence_read_cannot_be_replayed_against_another_company(): void
    {
        $a = $this->makeBatch(['team_uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'])->team_uuid;
        $b = $this->makeBatch(['team_uuid' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'])->team_uuid;
        $this->assertInstanceOf(LicenceBatch::class, LicenceBatch::query()->first());

        $this->read($a, $a)->assertOk();                 // the read it was signed for
        $this->read($a, $b)->assertStatus(401);          // the same signature, another company
        $this->read($a, $a, legacy: true)->assertStatus(401); // the old form with no path is no longer accepted
        $this->read($a, $a, time() - 4000)->assertStatus(401);
    }

    public function test_the_path_binding_covers_the_method_and_the_exact_path(): void
    {
        $this->assertNotSame(
            LicenceSignature::signRead('s', 100, 'GET', '/api/entitlements/x'),
            LicenceSignature::signRead('s', 100, 'GET', '/api/entitlements/y'),
        );
        $this->assertNotSame(
            LicenceSignature::signRead('s', 100, 'GET', '/api/entitlements/x'),
            LicenceSignature::signRead('s', 100, 'POST', '/api/entitlements/x'),
        );
    }

    public function test_central_sign_in_is_forced_on_in_production_whatever_the_host_env_says(): void
    {
        $set = function (string $key, ?string $value): void {
            foreach ([&$_ENV, &$_SERVER] as &$bag) {
                $value === null ? $bag[$key] = '' : $bag[$key] = $value;
            }
            putenv($key.'='.($value ?? ''));
        };
        $load = function (string $env, ?string $flag) use ($set): bool {
            $saved = [env('APP_ENV'), env('DOTSSO_ENABLED')];
            $set('APP_ENV', $env);
            $set('DOTSSO_ENABLED', $flag);
            try {
                return (bool) (require config_path('dotsso.php'))['enabled'];
            } finally {
                $set('APP_ENV', $saved[0]);
                $set('DOTSSO_ENABLED', $saved[1] === null ? null : (is_bool($saved[1]) ? ($saved[1] ? 'true' : 'false') : (string) $saved[1]));
            }
        };

        $this->assertTrue($load('production', 'false'), 'a host .env that says false is overridden in production');
        $this->assertTrue($load('production', null), 'a host .env that lost the line still has it on');
        $this->assertFalse($load('local', 'false'), 'outside production the flag decides');
        $this->assertTrue($load('local', 'true'));
    }

    public function test_an_unverified_email_cannot_reach_the_books(): void
    {
        $user = User::factory()->withPersonalTeam()->unverified()->create();

        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('verification.notice'));
        $this->get(route('transactions.index'))->assertRedirect(route('verification.notice'));
    }
}
