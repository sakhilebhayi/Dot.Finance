<?php

namespace App\Http\Controllers\Api\Billing;

use App\Http\Controllers\Controller;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingInvoice;
use App\Models\Billing\BillingSubscription;
use App\Services\Billing\BillingApi;
use App\Services\Billing\BillingEvents;
use App\Services\Paystack\PaystackException;
use App\Services\Paystack\PaystackGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A platform's view of an account's subscriptions and invoices (only those it sold), and cancelling one. Cancelling stops renewals at
 * Paystack and keeps what was paid for until the period ends; a checkout never paid is simply ended.
 */
class SubscriptionController extends Controller
{
    public function index(Request $request, string $id): JsonResponse
    {
        $account = $this->account($request, $id);
        if ($account === null) {
            return BillingApi::error('account_not_found', 'No account with that id is linked to this platform.', 404);
        }

        $subscriptions = BillingSubscription::query()->with(['account', 'items.product', 'items.price'])->where('billing_account_id', $account->id)
            ->where('billing_platform_id', BillingApi::platform($request)->id)->where('status', '<>', BillingSubscription::ABANDONED)->orderBy('id')->get();

        return response()->json(['subscriptions' => $subscriptions->map(fn (BillingSubscription $s) => $s->toApi())->all()]);
    }

    public function invoices(Request $request, string $id): JsonResponse
    {
        $account = $this->account($request, $id);
        if ($account === null) {
            return BillingApi::error('account_not_found', 'No account with that id is linked to this platform.', 404);
        }

        $invoices = BillingInvoice::query()->where('billing_account_id', $account->id)->where('status', '<>', 'void')
            ->whereHas('subscription', fn ($q) => $q->where('billing_platform_id', BillingApi::platform($request)->id))->orderBy('id')->get();

        return response()->json(['invoices' => $invoices->map(fn (BillingInvoice $i) => $i->toApi())->all()]);
    }

    public function cancel(Request $request, string $id, PaystackGateway $gateway, BillingEvents $events): JsonResponse
    {
        $subscription = BillingSubscription::query()->where('uuid', strtolower($id))->where('billing_platform_id', BillingApi::platform($request)->id)->first();
        if ($subscription === null) {
            return BillingApi::error('subscription_not_found', 'No subscription with that id belongs to this platform.', 404);
        }

        if ($subscription->status === BillingSubscription::PENDING) {
            DB::transaction(function () use ($subscription) {
                $subscription->forceFill(['status' => BillingSubscription::ENDED, 'cancelled_at' => now()])->save();
                $subscription->invoices()->where('status', 'open')->update(['status' => 'void']);
            });
        } elseif (in_array($subscription->status, [BillingSubscription::ACTIVE, BillingSubscription::PAST_DUE], true)) {
            if ($subscription->paystack_subscription_code !== null && $subscription->paystack_email_token !== null) {
                try {
                    $gateway->disableSubscription($subscription->paystack_subscription_code, $subscription->paystack_email_token);
                } catch (PaystackException) {
                    return BillingApi::error('payments_unavailable', 'Paystack could not stop the renewals; try again.', 503);
                }
            } else {
                $subscription->forceFill(['needs_review' => true]); // Paystack has not told Finance the subscription code yet: a person checks it stopped.
            }

            $subscription->forceFill(['status' => BillingSubscription::CANCELLED, 'cancel_at_period_end' => true, 'cancelled_at' => now()])->save();
            $events->subscriptionChanged($subscription, 'subscription.cancelled', ['by' => 'platform']);
        }

        return response()->json(['subscription' => $subscription->refresh()->load(['account', 'items.product', 'items.price'])->toApi()]);
    }

    private function account(Request $request, string $id): ?BillingAccount
    {
        $account = BillingAccount::query()->where('uuid', strtolower($id))->first();

        return $account !== null && $account->isLinkedTo(BillingApi::platform($request)) ? $account : null;
    }
}
