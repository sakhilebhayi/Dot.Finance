<?php

namespace App\Services\Billing;

use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingInvoice;
use App\Models\Billing\BillingPlatform;
use App\Models\Billing\BillingSubscription;
use App\Services\Paystack\CommercialGate;
use App\Services\Paystack\PaystackException;
use App\Services\Paystack\PaystackGateway;
use App\Services\Paystack\PlanRegistry;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Starts a purchase (central billing 2e): prices the basket, makes a pending subscription with its lines and an open invoice, and asks
 * Paystack for a hosted checkout on a recurring plan of that total. Nothing is granted here: only a verified payment (the webhook)
 * activates the subscription. A live key starts nothing unless the commercial gate allows it.
 */
final class BillingCheckout
{
    public function __construct(
        private readonly BillingQuotes $quotes,
        private readonly PaystackGateway $gateway,
        private readonly CommercialGate $gate,
        private readonly PlanRegistry $plans,
    ) {}

    /**
     * @param  array<string, mixed>  $input  account, items, interval, email?, return_url?
     * @return array{subscription: BillingSubscription, invoice: BillingInvoice}
     *
     * @throws DomainException with a stable code, and PaystackException when Paystack could not start the checkout
     */
    public function start(BillingPlatform $platform, array $input): array
    {
        $account = BillingAccount::query()->where('uuid', strtolower((string) ($input['account'] ?? '')))->first();
        if ($account === null || ! $account->isLinkedTo($platform)) {
            throw new DomainException('account_not_found');
        }
        if ($account->status !== 'active') {
            throw new DomainException('account_closed');
        }

        $interval = (string) ($input['interval'] ?? '');
        if (! in_array($interval, ['month', 'year'], true)) {
            throw new DomainException('interval_not_recurring');
        }

        $email = strtolower(trim((string) ($input['email'] ?? $account->billing_email ?? '')));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new DomainException('email_required');
        }

        $return = $input['return_url'] ?? null;
        if ($return !== null && (! is_string($return) || mb_strlen($return) > 255 || filter_var($return, FILTER_VALIDATE_URL) === false || ! str_starts_with($return, 'https://'))) {
            throw new DomainException('return_url_invalid');
        }

        $quote = $this->quotes->quote($platform, $input['items'] ?? null, $interval);

        if (! $this->gateway->enabled() || ! $this->gate->mayStartPayments()) {
            throw new DomainException('payments_unavailable');
        }

        [$subscription, $invoice] = DB::transaction(function () use ($platform, $account, $quote, $email, $return) {
            $subscription = BillingSubscription::query()->create([
                'uuid' => (string) Str::uuid(), 'billing_account_id' => $account->id, 'billing_platform_id' => $platform->id, 'status' => BillingSubscription::PENDING,
                'interval' => $quote['interval'], 'total_cents' => $quote['total_cents'], 'currency' => 'ZAR', 'customer_email' => $email, 'return_url' => $return,
            ]);

            foreach ($quote['lines'] as $line) {
                $subscription->items()->create([
                    'billing_product_id' => $line['product']->id, 'billing_price_id' => $line['price']->id, 'quantity' => $line['quantity'],
                    'unit_cents' => $line['unit_cents'], 'line_cents' => $line['line_cents'],
                ]);
            }

            return [$subscription, BillingInvoices::open($subscription, BillingQuotes::toApi($quote))];
        });

        $reference = 'bil_'.str_replace('-', '', $subscription->uuid);

        try {
            $plan = $this->plans->forAmount($quote['total_cents'], 'ZAR', $interval, 'billing');
            $subscription->forceFill(['paystack_reference' => $reference, 'paystack_plan_code' => $plan->plan_code])->save();
            $init = $this->gateway->initializeTransaction($email, $quote['total_cents'], 'ZAR', $reference, $plan->plan_code,
                $return ?? (filled(config('billing.return_url')) ? (string) config('billing.return_url') : null),
                ['subscription' => $subscription->uuid, 'account' => $account->uuid, 'platform' => $platform->code]);
        } catch (PaystackException $e) {
            $subscription->forceFill(['status' => BillingSubscription::ABANDONED])->save();
            $invoice->forceFill(['status' => 'void'])->save();

            throw $e;
        }

        $subscription->forceFill(['checkout_url' => $init['authorization_url']])->save();

        return ['subscription' => $subscription->refresh(), 'invoice' => $invoice];
    }
}
