<?php

namespace App\Http\Middleware;

use App\Models\Billing\BillingIdempotencyKey;
use App\Services\Billing\BillingApi;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every Billing API v1 write carries an Idempotency-Key, unique per platform for 24 hours. The first request with a key runs and its
 * answer is stored; a repeat with the same request gets the stored answer (header Idempotent-Replayed: true) and changes nothing; a
 * repeat with a different request is refused (422), and one that arrives while the first is still running gets 409. A 5xx answer is
 * not stored, so the platform can retry with the same key. The claim is a unique key, never a row lock (SQLite in production).
 * Runs after VerifyBillingPlatformCall, so the platform is known.
 */
class BillingIdempotency
{
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        $key = (string) $request->header('Idempotency-Key');

        if (preg_match('/^[A-Za-z0-9._:-]{8,120}$/', $key) !== 1) {
            return BillingApi::error('idempotency_key_required', 'Send an Idempotency-Key header of 8 to 120 letters, digits, dots, dashes, colons or underscores.', 400);
        }

        $platform = BillingApi::platform($request);
        $hash = hash('sha256', $request->method().' '.$request->getPathInfo().' '.$request->getContent());

        try {
            // Its own savepoint: on Postgres a duplicate-key error would otherwise abort the surrounding transaction.
            $claim = DB::transaction(fn () => BillingIdempotencyKey::query()->create(['billing_platform_id' => $platform->id, 'idempotency_key' => $key, 'request_hash' => $hash]));
        } catch (UniqueConstraintViolationException) {
            $stored = BillingIdempotencyKey::query()->where('billing_platform_id', $platform->id)->where('idempotency_key', $key)->first();

            if ($stored === null) {
                return BillingApi::error('request_in_progress', 'Retry this request shortly.', 409);
            }

            if (! hash_equals($stored->request_hash, $hash)) {
                return BillingApi::error('idempotency_key_reused', 'This Idempotency-Key was already used for a different request.', 422);
            }

            if ($stored->response_status === null) {
                return BillingApi::error('request_in_progress', 'The first request with this Idempotency-Key is still running.', 409);
            }

            return (new JsonResponse(json_decode((string) $stored->response_body, true), $stored->response_status))->header('Idempotent-Replayed', 'true');
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $claim->delete();

            throw $e;
        }

        if ($response->getStatusCode() >= 500) {
            $claim->delete();
        } else {
            $claim->forceFill(['response_status' => $response->getStatusCode(), 'response_body' => (string) $response->getContent()])->save();
        }

        return $response;
    }
}
