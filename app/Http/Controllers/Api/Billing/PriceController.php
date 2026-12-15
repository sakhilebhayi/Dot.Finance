<?php

namespace App\Http\Controllers\Api\Billing;

use App\Http\Controllers\Controller;
use App\Models\Billing\BillingPrice;
use App\Models\Billing\BillingProduct;
use App\Services\Billing\BillingApi;
use App\Services\Billing\PriceBook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/billing/v1/prices[?product=code]: the prices in force for the calling platform's approved products, for display. Platforms
 * show this answer, never a copy of their own. Another platform's product reads as not found.
 */
class PriceController extends Controller
{
    public function __invoke(Request $request, PriceBook $book): JsonResponse
    {
        $platform = BillingApi::platform($request);
        $products = BillingProduct::query()->where('billing_platform_id', $platform->id)->where('status', BillingProduct::APPROVED)->orderBy('code');

        if ($request->filled('product')) {
            $products->where('code', (string) $request->query('product'));

            if (! $products->exists()) {
                return BillingApi::error('product_not_found', 'No approved product of this platform has that code.', 404);
            }
        }

        $prices = [];
        foreach ($products->get() as $product) {
            foreach (BillingPrice::INTERVALS as $interval) {
                $price = $book->current($product, $interval);
                if ($price !== null) {
                    $prices[] = $price->toApi();
                }
            }
        }

        return response()->json(['prices' => $prices, 'as_of' => now()->utc()->toIso8601String()]);
    }
}
