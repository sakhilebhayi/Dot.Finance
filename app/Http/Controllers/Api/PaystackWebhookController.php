<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Licences\PaystackWebhookEvent;
use App\Services\Licences\PaystackSignature;
use App\Services\Paystack\PaystackException;
use App\Services\Paystack\PaystackWebhookHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * POST /api/paystack/webhook. Order: size cap, signature (HMAC-SHA512 of the RAW body with the secret key, constant time; anything
 * unverified gets the same 401 and touches nothing), then the event is recorded once by key and processed. A duplicate delivery
 * answers 200 and does nothing. A failure we want Paystack to retry (verification down, an exception) answers 500 and leaves the
 * event unprocessed. An event about something Finance does not know yet answers 200 "waiting" and is replayed by licences:webhooks
 * (and run again if Paystack redelivers it). The body is never logged (it holds customer details); it is kept encrypted for replay.
 */
class PaystackWebhookController extends Controller
{
    private const MAX_BODY_BYTES = 262144;

    public function __invoke(Request $request, PaystackWebhookHandler $handler): JsonResponse
    {
        $raw = $request->getContent();

        if (strlen($raw) > self::MAX_BODY_BYTES) {
            return response()->json(['error' => 'payload_too_large'], 413);
        }

        if (! PaystackSignature::valid($raw, $request->header('x-paystack-signature'), config('paystack.secret_key'))) {
            Log::warning('Paystack webhook refused.', ['reason' => 'not configured, or bad signature']);

            return response()->json(['error' => 'invalid_request'], 401);
        }

        $body = json_decode($raw, true);

        if (! is_array($body) || ! is_string($body['event'] ?? null) || ! is_array($body['data'] ?? null)) {
            return response()->json(['error' => 'bad_request'], 400);
        }

        $type = $body['event'];
        $data = $body['data'];
        $row = $handler->record($raw, $type, $data);

        // A finished event is a duplicate delivery. A waiting one (it arrived before what it is about) is run again.
        if (in_array($row->status, PaystackWebhookEvent::FINISHED, true)) {
            return response()->json(['status' => 'duplicate']);
        }

        try {
            $outcome = $handler->run($row, $type, $data);
        } catch (PaystackException $e) {
            Log::warning('Paystack webhook could not be verified server-side; Paystack will retry.', ['event' => $type, 'transient' => $e->transient]);

            return response()->json(['error' => 'verification_unavailable'], 503);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'processing_failed'], 500);
        }

        return response()->json(['status' => $outcome]);
    }
}
