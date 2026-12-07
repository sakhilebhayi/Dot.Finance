<?php

namespace Dot\Connect\Hub;

use Dot\Connect\Exceptions\ConnectUnavailable;
use Illuminate\Support\Facades\Cache;

/**
 * Asks InfoDot for a pass to call another platform. InfoDot decides: the pair must be connected, the scopes must be
 * ones the pair is allowed, and for a person, that person must be signed in to this platform, belong to the company
 * and be allowed to use both platforms. A pass is kept until shortly before it runs out and then asked for again.
 */
class Passes
{
    public function __construct(private Hub $hub) {}

    /**
     * A pass for this platform acting as itself. When the call is about one company, name it: InfoDot issues nothing
     * for a pair that company has stopped (the refusal arrives as ConnectUnavailable, reason `invalid_grant`).
     *
     * @param  list<string>  $scopes
     */
    public function service(string $platform, array $scopes, ?string $companyUuid = null): string
    {
        return $this->obtain(['grant_type' => 'client_credentials', 'audience' => $platform, 'scope' => implode(' ', $scopes)]
            + ($companyUuid === null || $companyUuid === '' ? [] : ['company' => $companyUuid]));
    }

    /** @param  list<string>  $scopes */
    public function onBehalf(string $platform, array $scopes, string $personUuid, string $companyUuid): string
    {
        return $this->obtain([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:token-exchange',
            'audience' => $platform,
            'scope' => implode(' ', $scopes),
            'subject' => $personUuid,
            'company' => $companyUuid,
        ]);
    }

    /** Drop every pass held for a person (they signed out, or left the company). */
    public function forgetPerson(string $personUuid): void
    {
        Cache::put('dotconnect:pass-epoch:'.hash('sha256', $personUuid), (string) microtime(true), 3600);
    }

    /** @param  array<string, string>  $ask */
    private function obtain(array $ask): string
    {
        $epoch = isset($ask['subject']) ? (string) Cache::get('dotconnect:pass-epoch:'.hash('sha256', $ask['subject']), '') : '';
        $key = 'dotconnect:pass:'.hash('sha256', json_encode($ask).'|'.$epoch);
        $held = Cache::get($key);

        if (is_string($held) && $held !== '') {
            return $held;
        }

        try {
            $response = $this->hub->request()->asForm()->post('/token', $ask);
        } catch (ConnectUnavailable $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ConnectUnavailable('unreachable', 'InfoDot could not be reached for a pass.');
        }

        $pass = $response->json('access_token');

        if (! $response->successful() || ! is_string($pass) || $pass === '') {
            $error = $response->json('error');

            throw new ConnectUnavailable(is_string($error) && $error !== '' ? $error : 'refused', 'InfoDot refused a pass ('.$response->status().').');
        }

        $seconds = (int) $response->json('expires_in', 0) - 30;

        if ($seconds > 0) {
            Cache::put($key, $pass, $seconds);
        }

        return $pass;
    }
}
