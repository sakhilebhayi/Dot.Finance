<?php

namespace Dot\Connect\Jwt;

use Dot\Connect\Exceptions\PassRejected;
use Dot\Connect\Support\Connect;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * InfoDot's public signing keys, read from its JWKS at the configured address (never from anything in a request) and
 * cached, so a pass is checked on the platform without a call to InfoDot. Public material only.
 */
class Keys
{
    public static function pem(?string $kid): string
    {
        if (! Connect::hubIsAcceptable()) {
            throw new PassRejected('The configured InfoDot address must be an https URL.');
        }

        $match = fn (array $keys) => collect($keys)->first(
            fn ($key) => is_array($key) && ($key['kty'] ?? '') === 'RSA' && ($key['alg'] ?? 'RS256') === 'RS256'
                && ($kid === null || ($key['kid'] ?? null) === $kid)
        );

        $cacheKey = 'dotconnect:jwks:'.md5(Connect::hub());
        $ttl = (int) config('dotconnect.jwks_cache_seconds', 3600);
        $fetch = function () {
            try {
                return (array) (Http::timeout((int) config('dotconnect.http_timeout_seconds', 5))->acceptJson()->get(Connect::hub().'/oauth/jwks')->throw()->json('keys') ?? []);
            } catch (\Throwable $e) {
                throw new PassRejected('InfoDot signing keys could not be read.', 0, $e);
            }
        };

        $key = $match((array) Cache::remember($cacheKey, $ttl, $fetch));

        // A rotated key: read the keys again once when the named kid is unknown, at most once a minute.
        if ($key === null && $kid !== null && Cache::add($cacheKey.':refresh', 1, 60)) {
            $keys = $fetch();
            Cache::put($cacheKey, $keys, $ttl);
            $key = $match($keys);
        }

        if ($key === null || ! isset($key['n'], $key['e'])) {
            throw new PassRejected('No matching signing key at InfoDot.');
        }

        return self::rsaPem((string) $key['n'], (string) $key['e']);
    }

    /** Assemble a SubjectPublicKeyInfo PEM from the JWK's modulus and exponent. */
    private static function rsaPem(string $n, string $e): string
    {
        $rsaKey = self::sequence(self::integer(self::b64url($n)).self::integer(self::b64url($e)));
        $bitString = chr(0x03).self::length(strlen($rsaKey) + 1).chr(0x00).$rsaKey;
        $algorithm = (string) hex2bin('300d06092a864886f70d0101010500'); // rsaEncryption, NULL params

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(self::sequence($algorithm.$bitString)), 64, "\n").'-----END PUBLIC KEY-----';
    }

    public static function b64url(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }

    private static function integer(string $bytes): string
    {
        if ($bytes !== '' && (ord($bytes[0]) & 0x80)) {
            $bytes = chr(0x00).$bytes; // keep the integer positive
        }

        return chr(0x02).self::length(strlen($bytes)).$bytes;
    }

    private static function sequence(string $bytes): string
    {
        return chr(0x30).self::length(strlen($bytes)).$bytes;
    }

    private static function length(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }

        $bytes = ltrim(pack('N', $length), "\0");

        return chr(0x80 | strlen($bytes)).$bytes;
    }
}
