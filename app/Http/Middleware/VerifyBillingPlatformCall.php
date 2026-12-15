<?php

namespace App\Http\Middleware;

use App\Models\Billing\BillingPlatformCredential;
use App\Services\Billing\BillingApi;
use App\Services\Billing\BillingSignature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate for Billing API v1. Order: size cap (413), signature (401, one generic answer for every cause: unknown or revoked key, key of
 * another platform, bad or stale signature), switch (503 api_disabled), platform paused (403). The platform is taken from the key,
 * never from the body; X-Dot-Platform must name the key's own platform. The body is never logged.
 */
class VerifyBillingPlatformCall
{
    public function handle(Request $request, Closure $next): Response
    {
        if (strlen($request->getContent()) > (int) config('billing.max_body_bytes', 65536)) {
            return BillingApi::error('payload_too_large', 'The request body is too large.', 413);
        }

        $credential = $this->verified($request);

        if ($credential === null) {
            Log::warning('Billing API call refused.', ['reason' => 'unknown key, or bad or stale signature', 'path' => $request->path()]);

            return BillingApi::error('unauthenticated', 'The request is not signed by an active platform key.', 401);
        }

        if (! config('billing.api_enabled')) {
            return BillingApi::error('api_disabled', 'Billing API v1 is not switched on.', 503);
        }

        if (! $credential->platform->isActive()) {
            return BillingApi::error('platform_paused', 'This platform is paused in the billing registry.', 403);
        }

        if ($credential->last_used_at === null || $credential->last_used_at->lt(now()->subMinute())) {
            $credential->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $request->attributes->set(BillingApi::CREDENTIAL, $credential);
        $request->attributes->set(BillingApi::PLATFORM, $credential->platform);

        return $next($request);
    }

    private function verified(Request $request): ?BillingPlatformCredential
    {
        $keyId = (string) $request->header('X-Dot-Key-Id');
        $platformCode = (string) $request->header('X-Dot-Platform');
        $timestampHeader = (string) $request->header('X-Dot-Timestamp');
        $timestamp = preg_match('/^\d{1,12}$/', $timestampHeader) === 1 ? (int) $timestampHeader : 0;

        if ($keyId === '' || strlen($keyId) > 40 || $timestamp === 0 || abs(time() - $timestamp) > (int) config('billing.tolerance_seconds', 300)) {
            return null;
        }

        $credential = BillingPlatformCredential::query()->with('platform')->where('key_id', $keyId)->whereNull('revoked_at')->first();

        if ($credential === null || ! hash_equals($credential->platform->code, $platformCode)) {
            return null;
        }

        $matches = BillingSignature::matches($credential->secret, $timestamp, $request->method(), $request->getPathInfo(), $request->getContent(), (string) $request->header('X-Dot-Signature'));

        return $matches ? $credential : null;
    }
}
