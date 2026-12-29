<?php

namespace App\Services\Billing;

use App\Models\Billing\BillingSubscription;
use App\Services\Paystack\PaystackGateway;
use App\Support\Ledger\Turns;

/**
 * Cancelling a subscription (central billing 2e, moved here in 2g so it is audited in one place). An unpaid checkout is ended and its
 * invoice voided; a paid one stops renewing at Paystack and keeps the period already paid for. When Paystack has not named its
 * subscription yet, a person is asked to check, and the link step stops it when Paystack does (BillingWebhookProcessor::linked).
 * A Paystack error is thrown before anything changes, so the platform can try again.
 */
final class BillingCancellation
{
    public function __construct(private readonly PaystackGateway $gateway, private readonly BillingEvents $events, private readonly BillingAudit $audit) {}

    public function cancel(BillingSubscription $subscription, string $actor): BillingSubscription
    {
        if ($subscription->status === BillingSubscription::PENDING) {
            $ended = Turns::on($subscription, function () use ($subscription, $actor): bool {
                if ($subscription->status !== BillingSubscription::PENDING) {
                    return false; // paid, or ended, a moment ago
                }
                $subscription->forceFill(['status' => BillingSubscription::ENDED, 'cancelled_at' => now()])->save();
                $subscription->invoices()->where('status', 'open')->update(['status' => 'void']);
                $this->audit->record('subscription.checkout_ended', 'subscription', $subscription->uuid, $actor, []);

                return true;
            });
            if (! $ended) {
                return $this->cancel($subscription, $actor);
            }
        } elseif (in_array($subscription->status, [BillingSubscription::ACTIVE, BillingSubscription::PAST_DUE], true)) {
            if ($subscription->paystack_subscription_code !== null && $subscription->paystack_email_token !== null) {
                $this->gateway->disableSubscription($subscription->paystack_subscription_code, $subscription->paystack_email_token);
            } else {
                $subscription->forceFill(['needs_review' => true]);
            }

            $subscription->forceFill(['status' => BillingSubscription::CANCELLED, 'cancel_at_period_end' => true, 'cancelled_at' => now()])->save();
            $this->events->subscriptionChanged($subscription, 'subscription.cancelled', $actor, ['by' => str_starts_with($actor, 'platform:') ? 'platform' : 'finance']);
        }

        return $subscription->refresh();
    }
}
