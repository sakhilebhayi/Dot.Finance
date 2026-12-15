<?php

namespace App\Http\Controllers\Api\Billing;

use App\Http\Controllers\Controller;
use App\Services\Billing\BillingApi;
use App\Services\Billing\PriceBook;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PUT /api/billing/v1/products/{code}: a platform registers or updates one of its products (name, kind, unit). Prices are never set
 * here. A new product starts pending and can be priced and sold only after Finance approves it.
 */
class ProductController extends Controller
{
    public function __invoke(Request $request, string $code, PriceBook $book): JsonResponse
    {
        $platform = BillingApi::platform($request);

        try {
            $product = $book->register($platform, $code, (string) $request->input('name', ''), (string) $request->input('kind', ''), (string) $request->input('unit', ''));
        } catch (DomainException $e) {
            $status = in_array($e->getMessage(), ['product_retired', 'product_kind_locked'], true) ? 409 : 422;

            return BillingApi::error($e->getMessage(), match ($e->getMessage()) {
                'product_code_invalid' => "A product code starts with \"{$platform->code}.\" and uses lowercase letters, digits, dots, dashes and underscores.",
                'product_kind_invalid' => 'kind is one of seat, allocation, plan or one_off.',
                'product_retired' => 'This product is retired.',
                'product_kind_locked' => 'An approved product keeps its kind; register a new product instead.',
                default => 'name (up to 120 characters) and unit (up to 40) are required.',
            }, $status);
        }

        return response()->json(['product' => ['code' => $product->code, 'name' => $product->name, 'kind' => $product->kind, 'unit' => $product->unit, 'status' => $product->status]], $product->wasRecentlyCreated ? 201 : 200);
    }
}
