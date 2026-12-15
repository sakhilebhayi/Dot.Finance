<?php

namespace App\Http\Controllers\Api\Billing;

use App\Http\Controllers\Controller;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingPayment;
use App\Services\Billing\BillingApi;
use App\Services\Billing\BillingEntitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/billing/v1/accounts/{id}/entitlements: what the business has paid for on the calling platform, per product (status active,
 * grace, suspended or none; quantity; period end; grace end). The platform enforces access from this; events are only hints.
 * GET /api/billing/v1/payments/{reference}: the status of one payment of this platform's subscriptions.
 */
class EntitlementController extends Controller
{
    public function show(Request $request, string $id, BillingEntitlements $entitlements): JsonResponse
    {
        $platform = BillingApi::platform($request);
        $account = BillingAccount::query()->where('uuid', strtolower($id))->first();

        if ($account === null || ! $account->isLinkedTo($platform)) {
            return BillingApi::error('account_not_found', 'No account with that id is linked to this platform.', 404);
        }

        return response()->json($entitlements->for($account, $platform));
    }

    public function payment(Request $request, string $reference): JsonResponse
    {
        $payment = BillingPayment::query()->where('paystack_reference', $reference)
            ->whereHas('subscription', fn ($q) => $q->where('billing_platform_id', BillingApi::platform($request)->id))->first();

        if ($payment === null) {
            return BillingApi::error('payment_not_found', 'No payment with that reference belongs to this platform.', 404);
        }

        return response()->json(['payment' => [
            'reference' => $payment->paystack_reference, 'status' => $payment->status, 'kind' => $payment->kind, 'amount_cents' => $payment->amount_cents,
            'refunded_cents' => $payment->refunded_cents, 'currency' => $payment->currency, 'paid_at' => $payment->paid_at->utc()->toIso8601String(),
            'subscription' => $payment->subscription?->uuid,
        ]]);
    }
}
