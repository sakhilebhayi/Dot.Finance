<?php

namespace App\Services\Billing;

use App\Models\Billing\BillingEventOut;
use App\Models\Billing\BillingPlatform;
use App\Models\Billing\BillingPlatformCredential;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends recorded events to each platform's webhook URL (central billing 2f). The body is signed like a v1 request, with the platform's
 * newest active key: X-Dot-Key-Id, X-Dot-Timestamp, X-Dot-Signature over "{timestamp}.POST.{url path}.{sha256 of body}", plus
 * X-Dot-Event-Id and X-Dot-Sequence. A 2xx answer is delivered; anything else is retried with growing waits (1, 2, 4 ... minutes, at
 * most 6 hours) and marked failed after event_max_attempts. A platform with no webhook URL reads entitlements instead; its events
 * wait. Redirects are not followed.
 */
final class BillingEventDelivery
{
    /** @return array{sent: int, retrying: int, failed: int} */
    public function deliverDue(int $limit = 100): array
    {
        $counts = ['sent' => 0, 'retrying' => 0, 'failed' => 0];

        BillingEventOut::query()->where('status', 'pending')->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('billing_account_id')->orderBy('sequence')->limit($limit)->get()
            ->each(function (BillingEventOut $event) use (&$counts) {
                $counts[$this->deliver($event)]++;
            });

        return $counts;
    }

    /** @return string sent|retrying|failed */
    public function deliver(BillingEventOut $event): string
    {
        $platform = BillingPlatform::query()->findOrFail($event->billing_platform_id);
        $key = BillingPlatformCredential::query()->where('billing_platform_id', $platform->id)->whereNull('revoked_at')->latest('id')->first();

        if ($platform->webhook_url === null || $key === null || ! $platform->isActive()) {
            $event->forceFill(['next_attempt_at' => now()->addHour(), 'last_error' => 'no webhook url, key or active platform'])->save();

            return 'retrying';
        }

        $body = (string) json_encode([
            'event_id' => $event->event_id, 'type' => $event->type, 'sequence' => $event->sequence,
            'account' => $event->payload['subscription']['account'] ?? null, 'occurred_at' => $event->created_at?->utc()->toIso8601String(), 'data' => $event->payload,
        ]);
        $timestamp = time();
        $path = (string) (parse_url($platform->webhook_url, PHP_URL_PATH) ?: '/');

        try {
            $response = Http::timeout(10)->withoutRedirecting()->withHeaders([
                'X-Dot-Platform' => $platform->code, 'X-Dot-Key-Id' => $key->key_id, 'X-Dot-Timestamp' => (string) $timestamp,
                'X-Dot-Signature' => BillingSignature::sign($key->secret, $timestamp, 'POST', $path, $body),
                'X-Dot-Event-Id' => $event->event_id, 'X-Dot-Sequence' => (string) $event->sequence,
            ])->withBody($body, 'application/json')->post($platform->webhook_url);
            $error = $response->successful() ? null : 'HTTP '.$response->status();
        } catch (Throwable $e) {
            $error = class_basename($e);
        }

        $attempts = $event->attempts + 1;

        if ($error === null) {
            $event->forceFill(['status' => 'sent', 'attempts' => $attempts, 'delivered_at' => now(), 'last_error' => null])->save();

            return 'sent';
        }

        $failed = $attempts >= (int) config('billing.event_max_attempts', 20);
        $event->forceFill([
            'status' => $failed ? 'failed' : 'pending', 'attempts' => $attempts, 'last_error' => mb_substr($error, 0, 200),
            'next_attempt_at' => $failed ? null : now()->addMinutes(min(360, 2 ** min($attempts - 1, 9))),
        ])->save();

        return $failed ? 'failed' : 'retrying';
    }
}
