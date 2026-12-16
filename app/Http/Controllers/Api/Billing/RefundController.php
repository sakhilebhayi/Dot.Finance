<?php

namespace App\Http\Controllers\Api\Billing;

use App\Http\Controllers\Controller;
use App\Services\Billing\BillingApi;
use App\Services\Billing\BillingRefunds;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/billing/v1/refund-requests: a platform asks for a refund of one of its payments. Nothing is refunded until a Finance
 * person with billing.refund approves it and Paystack confirms; the platform hears refund.processed.
 */
class RefundController extends Controller
{
    public function store(Request $request, BillingRefunds $refunds): JsonResponse
    {
        $amount = $request->input('amount_cents');
        if ($amount !== null && (! is_int($amount) || $amount < 1)) {
            return BillingApi::fromDomain(new DomainException('amount_invalid'));
        }

        try {
            $refund = $refunds->request(BillingApi::platform($request), (string) $request->input('payment', ''), $amount, (string) $request->input('reason', ''));
        } catch (DomainException $e) {
            return BillingApi::fromDomain($e);
        }

        return response()->json(['refund' => $refund->load('payment')->toApi()], 201);
    }
}
