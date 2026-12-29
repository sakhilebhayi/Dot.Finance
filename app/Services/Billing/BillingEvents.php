<?php

namespace App\Services\Billing;

use App\Models\Billing\BillingEventOut;
use App\Models\Billing\BillingSubscription;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records the events a platform must be told (central billing 2e). Each carries a unique event_id and the next sequence number for its
 * account and platform, given one at a time and kept apart by a unique key.
 */
final class BillingEvents
{
    public function __construct(private readonly BillingEntitlements $entitlements, private readonly BillingAudit $audit) {}

    /**
     * Records the change for the platform and in the audit chain. $actor names who caused it: paystack, system, platform:{code} or
     * user:{id}.
     *
     * @param  array<string, mixed>  $extra
     */
    public function subscriptionChanged(BillingSubscription $subscription, string $type, string $actor = 'system', array $extra = []): BillingEventOut
    {
        $subscription->loadMissing(['account', 'items.product', 'items.price']);

        // Every event carries the whole entitlement answer, so a missed event is healed by the next one (2f).
        $entitlements = $this->entitlements->for($subscription->account, $subscription->platform()->firstOrFail());

        $this->audit->record($type, 'subscription', $subscription->uuid, $actor, [
            'status' => $subscription->status, 'period_end' => $subscription->current_period_end?->utc()->toIso8601String(),
            'payment' => isset($extra['payment_reference']) ? (string) $extra['payment_reference'] : null,
        ]);

        return $this->record($subscription->billing_platform_id, $subscription->billing_account_id, $type, ['subscription' => $subscription->toApi(), 'entitlements' => $entitlements['entitlements']] + $extra);
    }

    /** @param  array<string, mixed>  $payload */
    public function record(int $platformId, int $accountId, string $type, array $payload): BillingEventOut
    {
        return DB::transaction(function () use ($platformId, $accountId, $type, $payload): BillingEventOut {
            BillingAudit::waitForTurn();

            return $this->write($platformId, $accountId, $type, $payload);
        });
    }

    /** @param  array<string, mixed>  $payload */
    private function write(int $platformId, int $accountId, string $type, array $payload): BillingEventOut
    {
        for ($attempt = 0; ; $attempt++) {
            $sequence = (int) BillingEventOut::query()->where('billing_account_id', $accountId)->where('billing_platform_id', $platformId)->max('sequence') + 1;

            try {
                // Its own savepoint: this runs inside the payment's transaction, which a sequence clash must not abort on Postgres.
                return DB::transaction(fn () => BillingEventOut::query()->create([
                    'event_id' => (string) Str::uuid(), 'billing_platform_id' => $platformId, 'billing_account_id' => $accountId, 'sequence' => $sequence,
                    'type' => $type, 'payload' => $payload, 'status' => 'pending', 'next_attempt_at' => now(),
                ]));
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 4) {
                    throw $e;
                }
            }
        }
    }
}
