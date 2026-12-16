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

    /** The answer for a DomainException whose message is a stable code. */
    public static function fromDomain(\DomainException $e): JsonResponse
    {
        [$status, $message] = match ($e->getMessage()) {
            'account_not_found' => [404, 'No account with that id is linked to this platform.'],
            'subscription_not_found' => [404, 'No subscription with that id belongs to this platform.'],
            'product_not_found' => [422, 'A product is not an approved product of this platform.'],
            'price_not_found' => [422, 'A product has no price in force for that interval.'],
            'items_invalid' => [422, 'items is a list of 1 to 20 {product, quantity} with whole quantities from 1 to 10000, each product once.'],
            'interval_invalid' => [422, 'interval is month, year or once.'],
            'interval_not_recurring' => [422, 'A checkout is for month or year.'],
            'email_required' => [422, 'Give the buyer\'s email, or set the account\'s billing email.'],
            'return_url_invalid' => [422, 'return_url must be an https:// URL.'],
            'account_closed' => [409, 'This billing account is closed.'],
            'payments_unavailable' => [503, 'Finance is not taking payments right now.'],
            'payment_not_found' => [404, 'No payment with that reference belongs to this platform.'],
            'payment_not_refundable' => [409, 'This payment is not one that can be refunded.'],
            'amount_invalid' => [422, 'amount_cents must be a whole number from 1 up to what is still refundable on the payment.'],
            'reason_required' => [422, 'Give a reason of up to 255 characters.'],
            default => [422, 'The request is not valid.'],
        };

        return self::error($e->getMessage(), $message, $status);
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
