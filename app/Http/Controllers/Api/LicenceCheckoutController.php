<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Licences\LicenceCheckout;
use App\Services\Licences\LicenceSignature;
use App\Services\Paystack\CommercialGate;
use App\Services\Paystack\PaystackException;
use App\Services\Paystack\PaystackGateway;
use App\Services\Paystack\PlanRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * POST /api/licences/checkout (R-53 contract). Server to server from InfoDot. Order: size cap (413), signature (401, the
 * same generic answer for every cause), feature switch (503 without a Paystack key), structure (422), then the checkout.
 * The amount, quantity and interval come only from the signed body; nothing a browser sent ever reaches here.
 * 200 {checkout_url, ...}; 409 when the batch_uuid exists with different terms; 502 when Paystack could not start it (retry).
 */
class LicenceCheckoutController extends Controller
{
    public function __invoke(Request $request, LicenceCheckout $checkout, PaystackGateway $paystack, CommercialGate $gate): JsonResponse
    {
        if (strlen($request->getContent()) > (int) config('licences.max_body_bytes', 16384)) {
            return response()->json(['error' => 'payload_too_large'], 413);
        }

        if (! LicenceSignature::valid($request, config('licences.infodot_secret'), (int) config('licences.tolerance_seconds', 300))) {
            Log::warning('Licence checkout refused.', ['reason' => 'not configured, or bad or stale signature']);

            return response()->json(['error' => 'invalid_request'], 401);
        }

        if (! $paystack->enabled() || ! $gate->mayStartPayments()) {
            return response()->json(['error' => 'payments_unavailable'], 503);
        }

        $body = json_decode($request->getContent(), true);
        $valid = Validator::make(is_array($body) && ! array_is_list($body) ? $body : [], [
            'batch_uuid' => ['required', 'uuid'],
            'team_uuid' => ['required', 'uuid'],
            'quantity' => ['required', 'integer', 'min:1', 'max:'.(int) config('licences.max_quantity', 1000)],
            'interval' => ['required', 'string', 'in:month,monthly,year,yearly,annual,annually'],
            'total_minor' => ['required', 'integer', 'min:1', 'max:2000000000'],
            'currency' => ['required', 'string', 'in:'.config('licences.currency', 'ZAR')],
            'customer' => ['required', 'array'],
            'customer.name' => ['required', 'string', 'max:200'],
            'customer.email' => ['required', 'email', 'max:200'],
            // Optional, stored for credit notes. VAT treatment is recorded only: amounts and VAT follow the seller's company settings.
            'customer.address' => ['nullable', 'array'],
            'customer.address.line1' => ['nullable', 'string', 'max:200'],
            'customer.address.line2' => ['nullable', 'string', 'max:200'],
            'customer.address.city' => ['nullable', 'string', 'max:120'],
            'customer.address.region' => ['nullable', 'string', 'max:120'],
            'customer.address.postal_code' => ['nullable', 'string', 'max:20'],
            'customer.address.country' => ['nullable', 'string', 'size:2'],
            'vat_treatment' => ['nullable', 'string', 'in:standard,zero_rated,exempt,outside_scope,reverse_charge'],
            // C8: a paid InfoDot platform plan rides the same checkout: one unit, with the platform and plan it is for.
            'product' => ['nullable', 'string', 'in:licences,platform_plan'],
            'platform' => ['required_if:product,platform_plan', 'prohibited_unless:product,platform_plan', 'string', 'regex:/\A[a-z][a-z0-9_-]{1,39}\z/'],
            'plan' => ['required_if:product,platform_plan', 'prohibited_unless:product,platform_plan', 'string', 'regex:/\A[a-z0-9][a-z0-9_-]{0,59}\z/'],
        ]);

        if (! $valid->fails() && ($body['product'] ?? null) === 'platform_plan' && (int) ($body['quantity'] ?? 0) !== 1) {
            return response()->json(['error' => 'invalid_request', 'errors' => ['quantity']], 422);
        }

        if ($valid->fails()) {
            return response()->json(['error' => 'invalid_request', 'errors' => $valid->errors()->keys()], 422);
        }

        $in = $valid->validated();
        $in['batch_uuid'] = strtolower($in['batch_uuid']);
        $in['team_uuid'] = strtolower($in['team_uuid']);
        $in['interval'] = strtolower($in['interval']);
        PlanRegistry::interval($in['interval']);

        try {
            $result = $checkout->start($in);
        } catch (PaystackException $e) {
            Log::warning('Licence checkout could not be started at Paystack.', ['batch_uuid' => $in['batch_uuid'], 'status' => $e->httpStatus, 'transient' => $e->transient]);

            return response()->json(['error' => 'provider_unavailable'], 502);
        }

        if ($result['outcome'] === 'conflict') {
            return response()->json(['error' => 'batch_conflict'], 409);
        }

        $batch = $result['batch'];

        return response()->json(['checkout_url' => $batch->checkout_url, 'batch_uuid' => $batch->batch_uuid, 'status' => $batch->status, 'replayed' => $result['outcome'] === 'replayed']);
    }
}
