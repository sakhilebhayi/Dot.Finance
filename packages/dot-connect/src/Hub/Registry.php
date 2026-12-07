<?php

namespace Dot\Connect\Hub;

use Dot\Connect\Exceptions\ConnectUnavailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The one list of Dot platforms, read from InfoDot instead of a hand-copied list in each platform. A copy is kept and
 * InfoDot is asked "has it changed?" every few minutes (it answers 304 when it has not). When InfoDot cannot be reached
 * the last copy is used; a platform that has never reached it uses the list shipped with the package (names and
 * addresses only, marked `bundled`).
 */
class Registry
{
    private const KEY = 'dotconnect:registry';

    public function __construct(private Hub $hub) {}

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $copy = Cache::get(self::KEY);
        $copy = is_array($copy) && isset($copy['platforms'], $copy['checked_at']) ? $copy : null;

        if ($copy !== null && $copy['checked_at'] > now()->getTimestamp() - (int) config('dotconnect.registry_ttl_seconds', 300)) {
            return $copy['platforms'];
        }

        try {
            $response = $this->hub->request()->withHeaders($copy !== null && $copy['etag'] ? ['If-None-Match' => $copy['etag']] : [])->get('/registry');

            if ($response->status() === 304 && $copy !== null) {
                $copy['checked_at'] = now()->getTimestamp();
            } elseif ($response->successful() && is_array($response->json('platforms'))) {
                $copy = ['platforms' => array_values($response->json('platforms')), 'etag' => $response->header('ETag') ?: null, 'checked_at' => now()->getTimestamp()];
            } else {
                throw new ConnectUnavailable('registry_refused', 'InfoDot answered '.$response->status().' to the registry read.');
            }

            Cache::forever(self::KEY, $copy);

            return $copy['platforms'];
        } catch (\Throwable $e) {
            if ($copy !== null) {
                // Ask again in a minute, not on every request.
                Cache::forever(self::KEY, ['checked_at' => now()->getTimestamp() - (int) config('dotconnect.registry_ttl_seconds', 300) + 60] + $copy);
                Log::warning('Dot Connect: the registry could not be refreshed; using the last copy.', ['reason' => $e->getMessage()]);

                return $copy['platforms'];
            }

            return $this->bundled();
        }
    }

    /** @return array<string, mixed>|null */
    public function platform(string $key): ?array
    {
        foreach ($this->all() as $platform) {
            if (($platform['key'] ?? null) === $key) {
                return $platform;
            }
        }

        return null;
    }

    /** The platform's address. Only ever from the registry: never from a request, a pass or an event. */
    public function url(string $key): string
    {
        $url = rtrim((string) ($this->platform($key)['url'] ?? ''), '/');

        if ($url === '') {
            throw new ConnectUnavailable('unknown_platform', 'No platform "'.$key.'" in the registry.');
        }

        return $url;
    }

    /**
     * What this platform may ask of another, as InfoDot lists it. Empty when the pair is not connected (or when only
     * the bundled list is available, which carries no permissions).
     *
     * @return list<string>
     */
    public function scopesFor(string $from, string $to): array
    {
        return array_values(array_map('strval', (array) ($this->platform($from)['calls'][$to] ?? [])));
    }

    public function forget(): void
    {
        Cache::forget(self::KEY);
    }

    /** @return list<array<string, mixed>> */
    private function bundled(): array
    {
        $list = json_decode((string) @file_get_contents(dirname(__DIR__, 2).'/resources/registry.json'), true);

        return array_values(array_map(fn (array $platform) => $platform + ['bundled' => true], is_array($list) ? $list : []));
    }
}
