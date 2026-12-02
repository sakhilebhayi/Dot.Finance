<?php

namespace App\Services\Licences;

use Illuminate\Http\Request;

/**
 * Verifies an InfoDot call: HMAC-SHA256 over "{timestamp}.{raw body}" sent as "sha256=<hex>", with the unix time in a
 * timestamp header, inside a 300 s window. The contract names X-Dot-Signature; every other Dot call uses X-InfoDot-Signature
 * with X-InfoDot-Timestamp. Reads of one company's data also sign the method and path (signRead). Both header families are accepted so either InfoDot implementation verifies. No secret = off.
 */
final class LicenceSignature
{
    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * A read that names its target: HMAC over "{timestamp}.{METHOD}.{path}.{body}". The path is the request path
     * (no host, no query), so a captured signature cannot be replayed against another company's URL (EA-3, S-05).
     */
    public static function signRead(string $secret, int $timestamp, string $method, string $path, string $body = ''): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.strtoupper($method).'.'.$path.'.'.$body, $secret);
    }

    /** @param  bool  $bindPath  the signature must cover the method and path (reads of one company's data) */
    public static function valid(Request $request, ?string $secret, int $tolerance = 300, bool $bindPath = false): bool
    {
        $secret = (string) $secret;
        $timestampHeader = (string) ($request->header('X-InfoDot-Timestamp') ?: $request->header('X-Dot-Timestamp'));
        $signature = (string) ($request->header('X-InfoDot-Signature') ?: $request->header('X-Dot-Signature'));

        $timestamp = preg_match('/^\d{1,12}$/', $timestampHeader) === 1 ? (int) $timestampHeader : 0;
        $key = $secret !== '' ? $secret : hash('sha256', 'dot-finance-unconfigured-licences');
        $given = str_starts_with($signature, 'sha256=') ? $signature : 'sha256='.$signature;

        $expected = $bindPath
            ? self::signRead($key, $timestamp, $request->method(), '/'.ltrim($request->getPathInfo(), '/'), $request->getContent())
            : self::sign($key, $timestamp, $request->getContent());
        $matches = hash_equals($expected, $given);
        $fresh = $timestamp !== 0 && abs(time() - $timestamp) <= $tolerance;

        return $secret !== '' && $matches && $fresh;
    }
}
