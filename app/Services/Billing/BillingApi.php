<?php

namespace App\Services\Billing;

use App\Models\Billing\BillingPlatform;
use App\Models\Billing\BillingPlatformCredential;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Shared pieces of Billing API v1: the error shape with stable codes, and the calling platform as the signature check found it. */
final class BillingApi
{
    public const PLATFORM = 'billing.platform';

    public const CREDENTIAL = 'billing.credential';

    public static function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }

    public static function platform(Request $request): BillingPlatform
    {
        $platform = $request->attributes->get(self::PLATFORM);

        abort_unless($platform instanceof BillingPlatform, 401);

        return $platform;
    }

    public static function credential(Request $request): BillingPlatformCredential
    {
        $credential = $request->attributes->get(self::CREDENTIAL);

        abort_unless($credential instanceof BillingPlatformCredential, 401);

        return $credential;
    }
}
