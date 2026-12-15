<?php

namespace App\Services\Billing;

use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingPlatform;
use App\Models\Billing\BillingProduct;
use App\Models\Billing\BillingSubscription;
use Carbon\CarbonImmutable;

/**
 * The authoritative answer to "what has this business paid for on this platform" (central billing 2f). Per product: status, quantity,
 * period end and grace end. The platform turns it into access; Finance never switches features.
 *
 * Per subscription, at a moment:
 *  - active: active until the period end plus a short slack for a late renewal notice, then grace, then suspended
 *  - past_due: grace until the period end plus grace_days, then suspended
 *  - cancelled: active until the period end, then nothing
 *  - anything else (pending, ended, abandoned, cancelled and over): nothing
 * Per product the best status wins (active, grace, suspended, none) and the quantities of active and grace subscriptions add up.
 */
final class BillingEntitlements
{
    private const RANK = ['active' => 3, 'grace' => 2, 'suspended' => 1, 'none' => 0];

    /** @return array{account: string, as_of: string, entitlements: list<array<string, mixed>>} */
    public function for(BillingAccount $account, BillingPlatform $platform, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();
        $products = BillingProduct::query()->where('billing_platform_id', $platform->id)->whereIn('status', [BillingProduct::APPROVED, BillingProduct::RETIRED])->orderBy('code')->get()->keyBy('id');
        $rows = [];

        foreach ($products as $product) {
            $rows[$product->id] = $this->emptyRow($product->code);
        }

        $subscriptions = BillingSubscription::query()->with('items')->where('billing_account_id', $account->id)->where('billing_platform_id', $platform->id)
            ->whereIn('status', [BillingSubscription::ACTIVE, BillingSubscription::PAST_DUE, BillingSubscription::CANCELLED])->get();

        foreach ($subscriptions as $subscription) {
            [$status, $graceEnd] = $this->stateOf($subscription, $at);

            foreach ($subscription->items as $item) {
                if (! isset($rows[$item->billing_product_id])) {
                    continue;
                }
                $row = &$rows[$item->billing_product_id];

                if (in_array($status, ['active', 'grace'], true)) {
                    $row['quantity'] += $item->quantity;
                }
                if (self::RANK[$status] > self::RANK[$row['status']]) {
                    $row['status'] = $status;
                }
                if ($status !== 'none') {
                    $end = $subscription->current_period_end?->utc()->toIso8601String();
                    $row['period_end'] = max($row['period_end'] ?? '', (string) $end) ?: null;
                    $row['grace_end'] = $graceEnd?->utc()->toIso8601String() ?? $row['grace_end'];
                    $row['cancel_at_period_end'] = $row['cancel_at_period_end'] || $subscription->status === BillingSubscription::CANCELLED;
                }
                unset($row);
            }
        }

        return ['account' => $account->uuid, 'as_of' => $at->utc()->toIso8601String(), 'entitlements' => array_values($rows)];
    }

    /** @return array{product: string, status: string, quantity: int, period_end: ?string, grace_end: ?string, cancel_at_period_end: bool} */
    private function emptyRow(string $code): array
    {
        return ['product' => $code, 'status' => 'none', 'quantity' => 0, 'period_end' => null, 'grace_end' => null, 'cancel_at_period_end' => false];
    }

    /** @return array{0: string, 1: ?CarbonImmutable} status and, for grace, when it ends */
    public function stateOf(BillingSubscription $subscription, CarbonImmutable $at): array
    {
        $end = $subscription->current_period_end === null ? null : CarbonImmutable::instance($subscription->current_period_end);

        if ($end === null) {
            return ['none', null];
        }

        $slackEnd = $end->addDays((int) config('billing.renewal_slack_days', 3));
        $graceEnd = $end->addDays((int) config('billing.grace_days', 14));

        return match ($subscription->status) {
            // No renewal notice yet: a little slack, then the same grace as a failed renewal, then suspended.
            BillingSubscription::ACTIVE => $at->lt($slackEnd) ? ['active', null] : ($at->lt($graceEnd) ? ['grace', $graceEnd] : ['suspended', null]),
            BillingSubscription::PAST_DUE => $at->lt($graceEnd) ? ['grace', $graceEnd] : ['suspended', null],
            BillingSubscription::CANCELLED => [$at->lt($end) ? 'active' : 'none', null],
            default => ['none', null],
        };
    }
}
