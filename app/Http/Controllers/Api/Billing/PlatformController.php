<?php

namespace App\Http\Controllers\Api\Billing;

use App\Http\Controllers\Controller;
use App\Services\Billing\BillingApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/billing/v1/platform: who the calling key belongs to, as the registry holds it. A platform's first call to prove its setup. */
class PlatformController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $platform = BillingApi::platform($request);

        return response()->json([
            'platform' => ['code' => $platform->code, 'name' => $platform->name, 'status' => $platform->status, 'api_version' => $platform->api_version],
            'key_id' => BillingApi::credential($request)->key_id,
            'as_of' => now()->utc()->toIso8601String(),
        ]);
    }
}
