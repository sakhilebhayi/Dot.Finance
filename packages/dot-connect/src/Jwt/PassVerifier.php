<?php

namespace Dot\Connect\Jwt;

use Dot\Connect\Exceptions\PassRejected;
use Dot\Connect\Support\Connect;

/**
 * Checks a pass on the platform, without a call to InfoDot: RS256 only (an unsigned or HMAC token is refused outright,
 * which also closes the key-confusion swap), signed by InfoDot's published key, issued by the configured InfoDot,
 * addressed to this platform, inside its few minutes of life. Nothing in the pass is trusted before all of that holds.
 */
class PassVerifier
{
    public function verify(string $jwt): Pass
    {
        $parts = explode('.', $jwt);

        if (count($parts) !== 3 || strlen($jwt) > 8192) {
            throw new PassRejected('Malformed pass.');
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
        $header = json_decode(Keys::b64url($encodedHeader), true);

        if (! is_array($header) || ($header['alg'] ?? null) !== 'RS256') {
            throw new PassRejected('Pass algorithm is not RS256.');
        }

        // An id_token from the sign-in is signed by the same key. It is not a pass and is never accepted as one.
        if (strtolower((string) ($header['typ'] ?? '')) !== 'at+jwt') {
            throw new PassRejected('Not a pass (wrong token type).');
        }

        $kid = $header['kid'] ?? null;

        if (openssl_verify($encodedHeader.'.'.$encodedPayload, Keys::b64url($encodedSignature), Keys::pem(is_string($kid) ? $kid : null), OPENSSL_ALGO_SHA256) !== 1) {
            throw new PassRejected('Pass signature verification failed.');
        }

        $claims = json_decode(Keys::b64url($encodedPayload), true);

        if (! is_array($claims)) {
            throw new PassRejected('Malformed pass payload.');
        }

        $leeway = (int) config('dotconnect.leeway_seconds', 30);
        $now = time();

        if (rtrim((string) ($claims['iss'] ?? ''), '/') !== Connect::hub()) {
            throw new PassRejected('Pass issuer mismatch.');
        }

        if (Connect::platform() === '' || ! in_array(Connect::platform(), array_map('strval', (array) ($claims['aud'] ?? [])), true)) {
            throw new PassRejected('Pass is for another platform.');
        }

        if (! isset($claims['exp'], $claims['iat']) || ! is_numeric($claims['exp']) || ! is_numeric($claims['iat'])) {
            throw new PassRejected('Pass has no lifetime.');
        }

        if ($now > $claims['exp'] + $leeway) {
            throw new PassRejected('Pass is expired.');
        }

        if ($claims['iat'] > $now + $leeway || (isset($claims['nbf']) && $claims['nbf'] > $now + $leeway)) {
            throw new PassRejected('Pass is not valid yet.');
        }

        if ((int) config('dotconnect.pass_max_lifetime_seconds', 900) < $claims['exp'] - $claims['iat']) {
            throw new PassRejected('Pass lifetime is longer than allowed.');
        }

        $caller = $claims['azp'] ?? null;
        $use = $claims['use'] ?? null;
        $subject = $claims['sub'] ?? null;
        $id = $claims['jti'] ?? null;

        if (! is_string($caller) || preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $caller) !== 1) {
            throw new PassRejected('Pass does not name its caller.');
        }

        if (! is_string($id) || $id === '' || ! is_string($subject) || $subject === '' || strlen($subject) > 64) {
            throw new PassRejected('Pass has no usable subject or id.');
        }

        $company = $claims['company'] ?? null;

        if ($use === Pass::SERVICE) {
            if ($subject !== 'platform:'.$caller || $company !== null) {
                throw new PassRejected('Service pass names someone other than its caller.');
            }
        } elseif ($use === Pass::ON_BEHALF) {
            if (str_starts_with($subject, 'platform:') || ! is_string($company) || $company === '' || strlen($company) > 64) {
                throw new PassRejected('Pass for a person does not name the person and the company.');
            }
        } else {
            throw new PassRejected('Pass has an unknown use.');
        }

        return new Pass(
            caller: $caller,
            use: $use,
            scopes: array_values(array_unique(array_filter(explode(' ', is_string($claims['scope'] ?? null) ? $claims['scope'] : '')))),
            personUuid: $use === Pass::ON_BEHALF ? $subject : null,
            companyUuid: $use === Pass::ON_BEHALF ? $company : null,
            role: $use === Pass::ON_BEHALF && is_string($claims['role'] ?? null) ? $claims['role'] : null,
            infodotRole: $use === Pass::ON_BEHALF && is_string($claims['infodot_role'] ?? null) ? $claims['infodot_role'] : null,
            id: $id,
            expiresAt: (int) $claims['exp'],
        );
    }
}
