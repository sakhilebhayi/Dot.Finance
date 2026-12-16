<?php

namespace App\Console\Commands\Billing;

use App\Models\Billing\BillingSubscription;
use App\Services\Billing\BillingEntitlements;
use App\Services\Billing\BillingEvents;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Turns the passing of time into events (central billing 2f): a cancelled subscription whose paid period is over is ended
 * (subscription.ended), and one whose grace ran out is marked suspended once (subscription.suspended). Entitlements already answer
 * by time; this only tells platforms that listen.
 */
#[Signature('billing:sweep')]
#[Description('End cancelled billing subscriptions past their period and mark suspended ones, sending one event each')]
class SweepSubscriptions extends Command
{
    public function handle(BillingEntitlements $entitlements, BillingEvents $events): int
    {
        $now = CarbonImmutable::now();
        $ended = 0;
        $suspended = 0;

        BillingSubscription::query()->where('status', BillingSubscription::CANCELLED)->where('current_period_end', '<=', $now)->each(function (BillingSubscription $s) use ($events, &$ended) {
            $s->forceFill(['status' => BillingSubscription::ENDED])->save();
            $events->subscriptionChanged($s, 'subscription.ended', 'system');
            $ended++;
        });

        BillingSubscription::query()->whereIn('status', [BillingSubscription::ACTIVE, BillingSubscription::PAST_DUE])->whereNull('suspended_at')->whereNotNull('current_period_end')
            ->each(function (BillingSubscription $s) use ($entitlements, $events, $now, &$suspended) {
                if ($entitlements->stateOf($s, $now)[0] === 'suspended') {
                    $s->forceFill(['suspended_at' => $now])->save();
                    $events->subscriptionChanged($s, 'subscription.suspended', 'system');
                    $suspended++;
                }
            });

        $this->info("ended {$ended}, suspended {$suspended}");

        return self::SUCCESS;
    }
}
