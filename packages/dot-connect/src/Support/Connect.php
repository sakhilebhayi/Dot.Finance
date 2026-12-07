<?php

namespace Dot\Connect\Support;

use Dot\Connect\Hub\Passes;
use Dot\Connect\Hub\Registry;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** The package's settings in one place, and the one-line way to call another platform. */
class Connect
{
    public const CONTRACT = 1;

    public static function enabled(): bool
    {
        return (bool) config('dotconnect.enabled') && static::platform() !== '' && static::hubIsAcceptable();
    }

    public static function platform(): string
    {
        return (string) config('dotconnect.platform');
    }

    public static function hub(): string
    {
        return rtrim((string) config('dotconnect.hub'), '/');
    }

    /** https only, except on a developer's own machine. A pass signed by anything else is worth nothing. */
    public static function hubIsAcceptable(): bool
    {
        $parts = parse_url(static::hub());
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($host === '' || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }

        if (($parts['scheme'] ?? '') === 'https') {
            return true;
        }

        return ($parts['scheme'] ?? '') === 'http'
            && (in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) || str_ends_with($host, '.localhost') || str_ends_with($host, '.test'));
    }

    /** The package version this platform holds (the last line of VERSION; the copy also records InfoDot's commit above it). */
    public static function version(): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", (string) @file_get_contents(dirname(__DIR__, 2).'/VERSION')))));

        return (string) (end($lines) ?: 'unknown');
    }

    /**
     * A request to another platform's Connect routes, carrying a pass InfoDot issued for exactly this pair and these
     * scopes. With a person and a company the pass says who the platform is acting for, and the other platform applies
     * that person's own permissions. With a company alone the platform acts as itself about that company, and InfoDot
     * refuses if the company has stopped the two platforms sharing.
     *
     * @param  list<string>  $scopes
     */
    public static function call(string $platform, array $scopes, ?string $personUuid = null, ?string $companyUuid = null): PendingRequest
    {
        $passes = app(Passes::class);
        $pass = $personUuid === null ? $passes->service($platform, $scopes, $companyUuid) : $passes->onBehalf($platform, $scopes, $personUuid, (string) $companyUuid);

        return Http::baseUrl(app(Registry::class)->url($platform).'/api/connect/v'.static::CONTRACT)
            ->withToken($pass)->acceptJson()->timeout((int) config('dotconnect.http_timeout_seconds', 5));
    }
}
