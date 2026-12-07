<?php

namespace Dot\Connect\Tests\Feature;

use Dot\Connect\Exceptions\PassRejected;
use Dot\Connect\Jwt\Pass;
use Dot\Connect\Jwt\PassVerifier;
use Dot\Connect\Tests\DotConnectTestCase;
use Dot\Connect\Tests\Support\FakeHub;
use PHPUnit\Framework\Attributes\DataProvider;

class PassVerifierTest extends DotConnectTestCase
{
    private function verify(string $jwt): Pass
    {
        return app(PassVerifier::class)->verify($jwt);
    }

    public function test_a_service_pass_from_infodot_is_accepted_and_read(): void
    {
        $pass = $this->verify($this->hub->pass(['scope' => 'events.deliver summary.read']));

        $this->assertSame('infodot', $pass->caller);
        $this->assertSame(Pass::SERVICE, $pass->use);
        $this->assertSame(['events.deliver', 'summary.read'], $pass->scopes);
        $this->assertTrue($pass->allows('summary.read'));
        $this->assertFalse($pass->allows('documents.write'));
        $this->assertFalse($pass->isForPerson());
        $this->assertNull($pass->personUuid);
        $this->assertNull($pass->companyUuid);
    }

    public function test_a_pass_for_a_person_carries_the_person_the_company_and_the_role(): void
    {
        $pass = $this->verify($this->hub->pass(['azp' => 'sheet', 'sub' => 'person-1', 'use' => 'on_behalf', 'company' => 'co-1', 'role' => 'editor', 'infodot_role' => 'manager', 'scope' => 'documents.read']));

        $this->assertTrue($pass->isForPerson());
        $this->assertSame(['sheet', 'person-1', 'co-1', 'editor', 'manager'], [$pass->caller, $pass->personUuid, $pass->companyUuid, $pass->role, $pass->infodotRole]);
    }

    public function test_the_keys_are_read_once_and_then_passes_are_checked_without_calling_infodot(): void
    {
        $this->verify($this->hub->pass());
        $this->verify($this->hub->pass());
        $this->verify($this->hub->pass());

        $this->assertSame(1, $this->hub->hits['jwks']);
    }

    /**
     * Times (iat, nbf, exp) are seconds from now. They are turned into clock times when the test runs, not when this
     * list is built: a host's whole suite can take longer than a pass lives, and the list is built before it starts.
     *
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function forgeries(): array
    {
        return [
            'for another platform' => [['aud' => 'finance'], []],
            'from another issuer' => [['iss' => 'https://evil.test'], []],
            'expired' => [['iat' => -900, 'nbf' => -900, 'exp' => -600], []],
            'not valid yet' => [['iat' => 600, 'nbf' => 600, 'exp' => 900], []],
            'lives too long' => [['exp' => 86400], []],
            'no expiry' => [['exp' => null], []],
            'no caller' => [['azp' => null, 'sub' => 'platform:infodot'], []],
            'caller is not a platform key' => [['azp' => 'Sheet;drop', 'sub' => 'platform:Sheet;drop'], []],
            'no id' => [['jti' => null], []],
            'unknown use' => [['use' => 'admin'], []],
            'service pass naming someone else' => [['azp' => 'sheet', 'sub' => 'platform:finance'], []],
            'service pass with a company' => [['company' => 'co-1'], []],
            'person pass without a company' => [['azp' => 'sheet', 'sub' => 'person-1', 'use' => 'on_behalf'], []],
            'person pass naming a platform' => [['azp' => 'sheet', 'sub' => 'platform:sheet', 'use' => 'on_behalf', 'company' => 'co-1'], []],
            'an id_token is not a pass' => [[], ['typ' => 'JWT']],
            'no token type' => [[], ['typ' => null]],
            'unsigned' => [[], ['alg' => 'none']],
            'hmac' => [[], ['alg' => 'HS256']],
            'unknown key' => [[], ['kid' => 'someone-elses-key']],
        ];
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $header
     */
    #[DataProvider('forgeries')]
    public function test_a_pass_that_is_not_exactly_right_is_refused(array $claims, array $header): void
    {
        foreach (['iat', 'nbf', 'exp'] as $time) {
            if (is_int($claims[$time] ?? null)) {
                $claims[$time] += time();
            }
        }

        $this->expectException(PassRejected::class);

        $this->verify($this->hub->pass($claims, $header));
    }

    public function test_a_pass_signed_by_another_key_is_refused(): void
    {
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        $this->expectException(PassRejected::class);
        $this->verify($this->hub->pass([], [], $other));
    }

    public function test_a_pass_whose_content_was_changed_after_signing_is_refused(): void
    {
        [$header, , $signature] = explode('.', $this->hub->pass(['scope' => 'summary.read']));
        $forged = $this->hub->b64((string) json_encode(['iss' => FakeHub::URL, 'aud' => 'files', 'azp' => 'infodot', 'sub' => 'platform:infodot', 'use' => 'service', 'scope' => 'documents.write', 'jti' => 'x', 'iat' => time(), 'exp' => time() + 300]));

        $this->expectException(PassRejected::class);
        $this->verify($header.'.'.$forged.'.'.$signature);
    }

    public function test_garbage_is_refused(): void
    {
        foreach (['', 'abc', 'a.b', 'a.b.c', str_repeat('a', 9000).'.b.c'] as $garbage) {
            try {
                $this->verify($garbage);
                $this->fail('accepted: '.substr($garbage, 0, 10));
            } catch (PassRejected) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_insecure_infodot_address_is_never_trusted(): void
    {
        config(['dotconnect.hub' => 'http://infodot.example.com']);

        $this->expectException(PassRejected::class);
        $this->verify($this->hub->pass(['iss' => 'http://infodot.example.com']));
    }

    public function test_when_the_keys_cannot_be_read_the_pass_is_refused(): void
    {
        $this->hub->down = true;

        $this->expectException(PassRejected::class);
        $this->verify($this->hub->pass());
    }
}
