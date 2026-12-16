<?php

namespace App\Services\Billing;

use App\Models\Billing\BillingInvoice;
use App\Models\Billing\BillingPayment;
use App\Models\Billing\BillingSubscription;
use App\Models\Licences\PaystackPlan;
use App\Services\Licences\LicencePeriods;
use App\Services\Licences\LicenceWebhookProcessor;
use App\Services\Paystack\PaystackException;
use App\Services\Paystack\PaystackGateway;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Applies a verified-signature Paystack event to a billing subscription (central billing 2e). The same rules as the licence books:
 * value only from a payment Finance re-verified with Paystack (success, ZAR, the subscription's exact total); one payment one row,
 * unique by reference; money that cannot be tied to exactly one subscription is recorded unmatched for a person; an event about a
 * subscription not linked yet waits; Paystack's event time keeps a late notice from undoing a newer state.
 */
final class BillingWebhookProcessor
{
    private ?CarbonImmutable $occurredAt = null;

    public function __construct(
        private readonly PaystackGateway $gateway,
        private readonly BillingEvents $events,
        private readonly BillingAudit $audit,
        private readonly BillingRefunds $refunds,
    ) {}

    /** Whether this event is about billing: our reference prefix, one of our subscriptions, or a plan made for billing. @param array<string, mixed> $data */
    public function claims(string $event, array $data): bool
    {
        $reference = (string) ($data['reference'] ?? $data['transaction']['reference'] ?? $data['transaction_reference'] ?? '');
        if (str_starts_with($reference, 'bil_')) {
            return true;
        }

        $code = $this->subscriptionCode($data);
        if ($code !== null && BillingSubscription::query()->where('paystack_subscription_code', $code)->exists()) {
            return true;
        }

        $plan = $data['plan']['plan_code'] ?? $data['subscription']['plan']['plan_code'] ?? null;

        return is_string($plan) && PaystackPlan::query()->where('plan_code', $plan)->where('product', 'billing')->exists();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return string processed|ignored|waiting
     *
     * @throws PaystackException when verification could not be done: the delivery must be retried
     */
    public function handle(string $event, array $data, ?CarbonImmutable $occurredAt = null): string
    {
        $this->occurredAt = $occurredAt;

        return match ($event) {
            'charge.success' => $this->settle((string) ($data['reference'] ?? ''), $data),
            'invoice.update' => ($data['paid'] ?? false) === true || ($data['status'] ?? '') === 'success'
                ? $this->settle((string) ($data['transaction']['reference'] ?? $data['transaction_reference'] ?? ''), $data) : LicenceWebhookProcessor::IGNORED,
            'subscription.create' => $this->linked($data),
            'invoice.payment_failed' => $this->failed($data),
            'subscription.disable', 'subscription.not_renew' => $this->cancelled($data),
            'refund.processed' => $this->refunded($data),
            default => LicenceWebhookProcessor::IGNORED,
        };
    }

    /** @param  array<string, mixed>  $hint */
    private function settle(string $reference, array $hint): string
    {
        if ($reference === '' || BillingPayment::query()->where('paystack_reference', $reference)->exists()) {
            return LicenceWebhookProcessor::IGNORED;
        }

        $tx = $this->gateway->verifyTransaction($reference);
        if ($tx['status'] !== 'success') {
            throw new PaystackException('Transaction is not successful at Paystack (status '.$tx['status'].').', null, true);
        }
        if ($tx['currency'] !== 'ZAR' || $tx['amount_minor'] < 1) {
            return LicenceWebhookProcessor::IGNORED;
        }

        $paidAt = $this->time($tx['paid_at']) ?? CarbonImmutable::now();
        $subscription = BillingSubscription::query()->where('paystack_reference', $reference)->first() ?? $this->renewalOf($tx, $hint);

        try {
            return DB::transaction(function () use ($reference, $tx, $paidAt, $subscription) {
                $locked = $subscription === null ? null : BillingSubscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();
                $initial = $locked !== null && $locked->paystack_reference === $reference;

                if ($locked === null || $tx['amount_minor'] !== $locked->total_cents || $locked->status === BillingSubscription::ABANDONED) {
                    $this->unmatched($reference, $tx, $paidAt, $locked, $initial);

                    return LicenceWebhookProcessor::PROCESSED;
                }

                $invoice = $initial ? $locked->invoices()->where('status', 'open')->oldest('id')->first() : null;
                $invoice ??= BillingInvoices::renewal($locked);

                if (in_array($locked->status, [BillingSubscription::CANCELLED, BillingSubscription::ENDED], true)) {
                    // Money on a subscription that is no longer renewing: recorded with its period, not reactivated, a person looks.
                    $end = LicencePeriods::end($paidAt, $locked->interval);
                    $this->payment($reference, $tx, $paidAt, $locked, $invoice, 'renewal');
                    BillingInvoices::markPaid($invoice, $paidAt, $paidAt, $end);
                    // The customer code lets the subscription Paystack makes from this charge be found and stopped (linked()).
                    $locked->forceFill(['needs_review' => true, 'paystack_customer_code' => $locked->paystack_customer_code ?? $tx['customer_code']])->save();

                    return LicenceWebhookProcessor::PROCESSED;
                }

                $previousEnd = $locked->current_period_end === null ? null : CarbonImmutable::instance($locked->current_period_end);
                $start = $initial || $previousEnd === null || $previousEnd->lt($paidAt->subDays(3)) ? $paidAt : $previousEnd;
                $end = LicencePeriods::end($start, $locked->interval);

                $this->payment($reference, $tx, $paidAt, $locked, $invoice, $initial ? 'initial' : 'renewal');
                BillingInvoices::markPaid($invoice, $paidAt, $start, $end);
                $wasActive = $locked->status === BillingSubscription::ACTIVE;
                $locked->forceFill(array_filter([
                    'status' => BillingSubscription::ACTIVE, 'current_period_start' => $start, 'current_period_end' => $end,
                    'paystack_customer_code' => $locked->paystack_customer_code ?? $tx['customer_code'],
                ], fn ($v) => $v !== null));
                $locked->suspended_at = null; // paid again: a later lapse is suspended (and announced) afresh
                $locked->save();

                $this->events->subscriptionChanged($locked, $initial ? 'subscription.activated' : ($wasActive ? 'subscription.renewed' : 'subscription.reactivated'), 'paystack', ['invoice' => $invoice->uuid, 'payment_reference' => $reference]);

                return LicenceWebhookProcessor::PROCESSED;
            });
        } catch (UniqueConstraintViolationException) {
            return LicenceWebhookProcessor::IGNORED; // the other event for this payment won the race
        }
    }

    /**
     * @param  array<string, mixed>  $tx
     * @param  array<string, mixed>  $hint
     */
    private function renewalOf(array $tx, array $hint): ?BillingSubscription
    {
        $code = $this->subscriptionCode($hint);
        if ($code !== null) {
            return BillingSubscription::query()->where('paystack_subscription_code', $code)->first();
        }

        $plan = $tx['plan_code'] ?? ($hint['plan']['plan_code'] ?? null);
        $customer = $tx['customer_code'] ?? ($hint['customer']['customer_code'] ?? null);
        if (! is_string($plan) || ! is_string($customer)) {
            return null;
        }

        $fits = BillingSubscription::query()->where('paystack_plan_code', $plan)->where('paystack_customer_code', $customer)
            ->whereIn('status', [BillingSubscription::ACTIVE, BillingSubscription::PAST_DUE, BillingSubscription::CANCELLED, BillingSubscription::ENDED])->get();

        if ($fits->count() > 1) {
            $fits->each(fn (BillingSubscription $s) => $s->forceFill(['needs_review' => true])->save());

            return null;
        }

        return $fits->first();
    }

    /** @param  array<string, mixed>  $tx */
    private function payment(string $reference, array $tx, CarbonImmutable $paidAt, BillingSubscription $subscription, BillingInvoice $invoice, string $kind): void
    {
        BillingPayment::query()->create([
            'paystack_reference' => $reference, 'billing_subscription_id' => $subscription->id, 'billing_invoice_id' => $invoice->id, 'kind' => $kind,
            'amount_cents' => $tx['amount_minor'], 'currency' => $tx['currency'], 'status' => 'paid', 'paid_at' => $paidAt, 'verified_at' => now(),
        ]);
        $this->audit->record('payment.recorded', 'payment', $reference, 'paystack', ['subscription' => $subscription->uuid, 'amount_cents' => (int) $tx['amount_minor'], 'kind' => $kind]);
    }

    /** @param  array<string, mixed>  $tx */
    private function unmatched(string $reference, array $tx, CarbonImmutable $paidAt, ?BillingSubscription $subscription, bool $initial): void
    {
        BillingPayment::query()->create([
            'paystack_reference' => $reference, 'billing_subscription_id' => $subscription?->id, 'kind' => $initial ? 'initial' : 'renewal',
            'amount_cents' => $tx['amount_minor'], 'currency' => $tx['currency'], 'status' => 'unmatched', 'paid_at' => $paidAt, 'verified_at' => now(),
        ]);
        $subscription?->forceFill(['needs_review' => true])->save();
        $this->audit->record('payment.unmatched', 'payment', $reference, 'paystack', ['subscription' => $subscription?->uuid, 'amount_cents' => (int) $tx['amount_minor']]);
        Log::warning('Billing payment recorded but not applied.', ['reference' => $reference, 'reason' => $subscription === null ? 'no subscription' : 'amount or state does not fit']);
    }

    /** @param  array<string, mixed>  $data */
    private function linked(array $data): string
    {
        $code = (string) ($data['subscription_code'] ?? '');
        $plan = (string) ($data['plan']['plan_code'] ?? '');
        $customer = (string) ($data['customer']['customer_code'] ?? '');

        if ($code === '' || $plan === '' || BillingSubscription::query()->where('paystack_subscription_code', $code)->exists()) {
            return LicenceWebhookProcessor::IGNORED;
        }

        // Paystack makes the subscription from the first charge, so it fits a paid subscription on that plan and customer not yet linked.
        $fits = BillingSubscription::query()->where('paystack_plan_code', $plan)->whereNull('paystack_subscription_code')
            ->when($customer !== '', fn ($q) => $q->where('paystack_customer_code', $customer))
            ->whereIn('status', [BillingSubscription::ACTIVE, BillingSubscription::PAST_DUE, BillingSubscription::CANCELLED, BillingSubscription::ENDED])->get();

        if ($fits->isEmpty()) {
            return LicenceWebhookProcessor::WAITING; // the first charge may not be settled yet
        }

        if ($fits->count() > 1) {
            $fits->each(fn (BillingSubscription $s) => $s->forceFill(['needs_review' => true])->save());
            Log::warning('A Paystack subscription fits several billing subscriptions; not linked.', ['candidates' => $fits->count()]);

            return LicenceWebhookProcessor::PROCESSED;
        }

        $subscription = $fits->first();
        $token = isset($data['email_token']) ? (string) $data['email_token'] : null;

        // Cancelled (or an unpaid checkout ended) before Paystack named its subscription: stop the renewals now. A Paystack error
        // leaves the event to be retried, so nothing is linked until the renewals are stopped.
        if (in_array($subscription->status, [BillingSubscription::CANCELLED, BillingSubscription::ENDED], true)) {
            if ($token === null) {
                $subscription->forceFill(['needs_review' => true])->save();
            } else {
                $this->gateway->disableSubscription($code, $token);
            }
        }

        $subscription->forceFill(array_filter(['paystack_subscription_code' => $code, 'paystack_email_token' => $token]))->save();
        $stopped = in_array($subscription->status, [BillingSubscription::CANCELLED, BillingSubscription::ENDED], true) && $token !== null;
        $this->audit->record($stopped ? 'subscription.linked_and_stopped' : 'subscription.linked', 'subscription', $subscription->uuid, 'paystack', ['code' => $code]);

        return LicenceWebhookProcessor::PROCESSED;
    }

    /** @param  array<string, mixed>  $data */
    private function failed(array $data): string
    {
        $code = $this->subscriptionCode($data);
        $subscription = $code === null ? null : BillingSubscription::query()->where('paystack_subscription_code', $code)->first();

        if ($subscription === null) {
            return $code === null ? LicenceWebhookProcessor::IGNORED : LicenceWebhookProcessor::WAITING;
        }

        if ($subscription->status !== BillingSubscription::ACTIVE) {
            return LicenceWebhookProcessor::IGNORED;
        }

        if ($this->occurredAt !== null && BillingPayment::query()->where('billing_subscription_id', $subscription->id)->where('status', 'paid')->where('paid_at', '>=', $this->occurredAt)->exists()) {
            return LicenceWebhookProcessor::IGNORED; // older than a payment we already hold
        }

        $subscription->forceFill(['status' => BillingSubscription::PAST_DUE])->save();
        $this->events->subscriptionChanged($subscription, 'subscription.past_due', 'paystack', ['reason' => 'payment_failed']);

        return LicenceWebhookProcessor::PROCESSED;
    }

    /** @param  array<string, mixed>  $data */
    private function cancelled(array $data): string
    {
        $code = $this->subscriptionCode($data);
        $subscription = $code === null ? null : BillingSubscription::query()->where('paystack_subscription_code', $code)->first();

        if ($subscription === null) {
            return $code === null ? LicenceWebhookProcessor::IGNORED : LicenceWebhookProcessor::WAITING;
        }

        if (in_array($subscription->status, [BillingSubscription::CANCELLED, BillingSubscription::ENDED], true)) {
            return LicenceWebhookProcessor::IGNORED;
        }

        $subscription->forceFill(['status' => BillingSubscription::CANCELLED, 'cancelled_at' => $this->occurredAt ?? now(), 'cancel_at_period_end' => true])->save();
        $this->events->subscriptionChanged($subscription, 'subscription.cancelled', 'paystack');

        return LicenceWebhookProcessor::PROCESSED;
    }

    /** Records a refund Paystack confirmed on the payment and closes the request it answers (2g). @param array<string, mixed> $data */
    private function refunded(array $data): string
    {
        $reference = (string) ($data['transaction_reference'] ?? $data['transaction']['reference'] ?? '');
        $payment = $reference === '' ? null : BillingPayment::query()->where('paystack_reference', $reference)->first();

        if ($payment === null) {
            return $reference === '' ? LicenceWebhookProcessor::IGNORED : LicenceWebhookProcessor::WAITING;
        }

        $refundId = (string) ($data['id'] ?? $data['refund_reference'] ?? 'refund-'.$reference);

        DB::transaction(function () use ($payment, $data, $refundId) {
            $locked = BillingPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $applied = array_map('strval', $locked->refund_ids ?? []);
            if (in_array($refundId, $applied, true)) {
                return;
            }

            $left = $locked->amount_cents - $locked->refunded_cents;
            $amount = min(isset($data['amount']) && is_numeric($data['amount']) && (int) $data['amount'] > 0 ? (int) $data['amount'] : $left, $left);
            if ($amount < 1) {
                return;
            }

            $total = $locked->refunded_cents + $amount;
            $locked->forceFill(['refunded_cents' => $total, 'refund_ids' => [...$applied, $refundId], 'status' => $total >= $locked->amount_cents ? 'refunded' : 'partially_refunded'])->save();

            // The request it answers (if it came through Finance) is done; the platform is told. Access is the platform's call.
            $refund = $this->refunds->processed($locked, $refundId, $amount);
            if ($locked->subscription !== null) {
                $this->events->subscriptionChanged($locked->subscription, 'refund.processed', 'paystack', [
                    'payment_reference' => $locked->paystack_reference, 'refund' => ['id' => $refund?->uuid, 'amount_cents' => $amount, 'refunded_cents' => $total],
                ]);
            }
        });

        return LicenceWebhookProcessor::PROCESSED;
    }

    /** @param  array<string, mixed>  $data */
    private function subscriptionCode(array $data): ?string
    {
        $code = $data['subscription']['subscription_code'] ?? $data['subscription_code'] ?? null;

        return is_string($code) && $code !== '' ? $code : null;
    }

    private function time(?string $value): ?CarbonImmutable
    {
        try {
            return $value === null || $value === '' ? null : CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
