<?php

namespace Dot\Connect\Hub;

use Dot\Connect\Exceptions\ConnectUnavailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A person's business context as InfoDot holds it: their companies, their role in each, the company's business
 * profile and whether that company may use this platform. Read once a minute per person at most.
 *
 * When InfoDot cannot be reached the last answer is used for a limited time (`context_stale_seconds`, fifteen minutes
 * by default). After that the answer is unknown and this throws: the platform must refuse, never guess (fail closed).
 */
class PersonContext
{
    public function __construct(private Hub $hub) {}

    /**
     * @return array<string, mixed>|null null when InfoDot does not know this person
     *
     * @throws ConnectUnavailable when InfoDot cannot be reached and there is no recent enough answer
     */
    public function for(string $personUuid): ?array
    {
        $key = $this->key($personUuid);
        $copy = Cache::get($key);
        $copy = is_array($copy) && array_key_exists('context', $copy) && isset($copy['read_at']) ? $copy : null;

        if ($copy !== null && $copy['read_at'] > now()->getTimestamp() - (int) config('dotconnect.context_ttl_seconds', 60)) {
            return $copy['context'];
        }

        try {
            $response = $this->hub->request()->get('/people/'.rawurlencode($personUuid).'/context');

            if ($response->status() === 404) {
                $context = null;
            } elseif ($response->successful() && is_array($response->json('person'))) {
                $context = (array) $response->json();
            } else {
                throw new ConnectUnavailable('context_refused', 'InfoDot answered '.$response->status().' to the context read.');
            }
        } catch (\Throwable $e) {
            $limit = (int) config('dotconnect.context_stale_seconds', 900);

            if ($copy !== null && $copy['read_at'] > now()->getTimestamp() - $limit) {
                Log::warning('Dot Connect: InfoDot could not be reached; using the last known context.', ['age_seconds' => now()->getTimestamp() - $copy['read_at']]);

                return $copy['context'];
            }

            throw $e instanceof ConnectUnavailable ? $e : new ConnectUnavailable('unreachable', 'InfoDot could not be reached for a context read.');
        }

        Cache::put($key, ['context' => $context, 'read_at' => now()->getTimestamp()], max(60, (int) config('dotconnect.context_stale_seconds', 900)));

        return $context;
    }

    /**
     * The person's entry for one company, or null when they are not in it (or are suspended or unverified, in which
     * case InfoDot lists no companies at all).
     *
     * @return array<string, mixed>|null
     */
    public function company(string $personUuid, string $companyUuid): ?array
    {
        foreach ((array) ($this->for($personUuid)['companies'] ?? []) as $company) {
            if (is_array($company) && ($company['uuid'] ?? null) === $companyUuid) {
                return $company;
            }
        }

        return null;
    }

    /** May this person work in this company on this platform right now? Unknown is no. */
    public function mayWorkIn(string $personUuid, string $companyUuid): bool
    {
        return (bool) ($this->company($personUuid, $companyUuid)['access']['allowed'] ?? false);
    }

    /**
     * Tell InfoDot the person chose this business here, so the choice follows them to every other platform. Returns
     * false when InfoDot did not take it (unreachable, or it refused); the platform's own switch stands either way.
     */
    public function choose(string $personUuid, string $companyUuid): bool
    {
        try {
            $response = $this->hub->request()->asJson()->put('/people/'.rawurlencode($personUuid).'/active-company', ['company' => $companyUuid]);
        } catch (\Throwable $e) {
            return false;
        }

        if (! $response->successful()) {
            return false;
        }

        $this->forget($personUuid);

        return true;
    }

    /** Drop the copy: the next read asks InfoDot. Called when an event says something about this person changed. */
    public function forget(string $personUuid): void
    {
        Cache::forget($this->key($personUuid));
    }

    private function key(string $personUuid): string
    {
        return 'dotconnect:context:'.hash('sha256', $personUuid);
    }
}
