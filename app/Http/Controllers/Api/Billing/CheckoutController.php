<?php

namespace App\Http\Controllers\Api\Billing;

use App\Http\Controllers\Controller;
use App\Services\Billing\BillingApi;
use App\Services\Billing\BillingCheckout;
use App\Services\Paystack\PaystackException;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/billing/v1/checkouts: starts a purchase and returns Paystack's checkout URL for the platform to send the buyer to. The
 * subscription stays pending until Paystack's verified payment arrives; the return to the platform proves nothing.
 */
class CheckoutController extends Controller
{
    public function __invoke(Request $request, BillingCheckout $checkout): JsonResponse
    {
        try {
            $started = $checkout->start(BillingApi::platform($request), $request->only(['account', 'items', 'interval', 'email', 'return_url']));
        } catch (DomainException $e) {
            return BillingApi::fromDomain($e);
        } catch (PaystackException $e) {
            Log::warning('Billing checkout could not start at Paystack.', ['transient' => $e->transient]);

            return BillingApi::error('payments_unavailable', 'Paystack could not start the checkout; try again.', 503);
        }

        $subscription = $started['subscription']->load(['account', 'items.product', 'items.price']);

        return response()->json([
            'subscription' => $subscription->toApi(),
            'invoice' => $started['invoice']->toApi(),
            'checkout_url' => $subscription->checkout_url,
        ], 201);
    }
}
