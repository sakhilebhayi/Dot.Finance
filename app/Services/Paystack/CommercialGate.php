<?php

namespace App\Services\Paystack;

use App\Services\Licences\LicenceSignature;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Whether a NEW payment may start at Paystack (InfoDot commercial readiness, C1 and C2).
 *
 * - A test key (sk_test_) may always start one: Paystack's test mode moves no money.
 * - A live key (sk_live_) may start one only while InfoDot answers that its commercial mode is live. InfoDot is asked through a signed,
 *   path-bound read (GET /api/commercial/mode); no answer, a refused answer or any mode but live means no.
 * - Any other key, or none, may not.
 *
 * It holds back only what starts a charge (initialising a transaction, creating a subscription). Verifying payments that already
 * happened, webhooks, renewals Paystack runs on its own, cancellations and refunds carry on whatever the mode, so nobody's paid access
 * or money is stranded when InfoDot steps back from live.
 */
class CommercialGate
{
    public const TEST = 'test';

    public const LIVE = 'live';

    public const UNKNOWN = 'unknown';

    public function keyMode(): string
    {
        $key = (string) config('paystack.secret_key');

        return match (true) {
            str_starts_with($key, 'sk_test_') => self::TEST,
            str_starts_with($key, 'sk_live_') => self::LIVE,
            default => self::UNKNOWN,
        };
    }

    public function mayStartPayments(): bool
    {
        return match ($this->keyMode()) {
            self::TEST => true,
            self::LIVE => $this->infodotIsLive(),
            default => false,
        };
    }

    /** @throws PaystackException when a new payment may not start */
    public function assertMayStartPayments(): void
    {
        if (! $this->mayStartPayments()) {
            throw new PaystackException('payments_off: InfoDot is not taking payments with this key.');
        }
    }

    /** InfoDot's answer, held for a short while so a burst of checkouts asks once; a "not live" answer is never held. */
    public function infodotIsLive(): bool
    {
        if (Cache::get('commercial-gate:live') === true) {
            return true;
        }

        $live = $this->askInfodot();

        if ($live) {
            Cache::put('commercial-gate:live', true, (int) config('paystack.commercial.cache_seconds', 30));
        }

        return $live;
    }

    private function askInfodot(): bool
    {
        $url = (string) config('paystack.commercial.mode_url');
        $secret = (string) config('licences.infodot_secret');

        if ($url === '' || $secret === '' || ! str_starts_with($url, 'https://')) {
            return false;
        }

        $ts = time();
        $path = '/'.ltrim((string) parse_url($url, PHP_URL_PATH), '/');

        try {
            $res = Http::timeout(5)->acceptJson()->withHeaders([
                'X-InfoDot-Timestamp' => (string) $ts, 'X-InfoDot-Signature' => LicenceSignature::signRead($secret, $ts, 'GET', $path),
            ])->get($url);
        } catch (Throwable) {
            return false;
        }

        return $res->ok() && $res->json('mode') === 'live' && $res->json('live') === true;
    }
}
