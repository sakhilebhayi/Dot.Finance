<?php

namespace App\Http\Controllers\Api\Billing;

use App\Http\Controllers\Controller;
use App\Services\Billing\BillingApi;
use App\Services\Billing\BillingQuotes;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /api/billing/v1/quotes: prices a basket of the platform's products for an interval. Charges nothing, stores nothing. */
class QuoteController extends Controller
{
    public function __invoke(Request $request, BillingQuotes $quotes): JsonResponse
    {
        try {
            $quote = $quotes->quote(BillingApi::platform($request), $request->input('items'), (string) $request->input('interval', ''));
        } catch (DomainException $e) {
            return BillingApi::fromDomain($e);
        }

        return response()->json(['quote' => BillingQuotes::toApi($quote)]);
    }
}
