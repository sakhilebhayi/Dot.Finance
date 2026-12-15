<?php

namespace App\Services\Billing;

/**
 * Billing API v1 request signature: HMAC-SHA256 with the platform key's secret over
 * "{timestamp}.{METHOD}.{path}.{sha256 of the raw body}", sent as "sha256=<hex>" in X-Dot-Signature with X-Dot-Timestamp (unix
 * seconds), X-Dot-Key-Id and X-Dot-Platform. The path is the request path with no host or query, so a signature cannot be replayed
 * against another route or account. The same scheme signs Finance's events to platforms.
 */
final class BillingSignature
{
    public static function sign(string $secret, int $timestamp, string $method, string $path, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.strtoupper($method).'.'.'/'.ltrim($path, '/').'.'.hash('sha256', $body), $secret);
    }

    public static function matches(string $secret, int $timestamp, string $method, string $path, string $body, string $given): bool
    {
        $given = str_starts_with($given, 'sha256=') ? $given : 'sha256='.$given;

        return $secret !== '' && hash_equals(self::sign($secret, $timestamp, $method, $path, $body), $given);
    }
}
