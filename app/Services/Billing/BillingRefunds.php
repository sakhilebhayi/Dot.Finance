<?php

namespace App\Services\Billing;

use App\Models\Billing\BillingPayment;
use App\Models\Billing\BillingPlatform;
use App\Models\Billing\BillingRefund;
use App\Models\User;
use App\Services\Paystack\CommercialGate;
use App\Services\Paystack\PaystackException;
use App\Services\Paystack\PaystackGateway;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Refunds for billing payments (central billing 2g). A platform asks; a Finance person with billing.refund approves or rejects.
 * Approving asks Paystack for the refund and changes no money: the payment's refunded amount moves only when Paystack's
 * refund.processed arrives (BillingWebhookProcessor), as for licence refunds.
 *
 * What can still be asked for = paid - refunded - every request still requested or approved but not yet processed.
 */
final class BillingRefunds
{
    public function __construct(
        private readonly PaystackGateway $gateway,
        private readonly CommercialGate $gate,
        private readonly BillingAudit $audit,
    ) {}

    public function request(BillingPlatform $platform, string $reference, ?int $amountCents, string $reason): BillingRefund
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw new DomainException('reason_required');
        }

        $payment = BillingPayment::query()->where('paystack_reference', $reference)
            ->whereHas('subscription', fn ($q) => $q->where('billing_platform_id', $platform->id))->first();

        if ($payment === null) {
            throw new DomainException('payment_not_found');
        }

        return DB::transaction(function () use ($payment, $platform, $amountCents, $reason) {
            $payment = BillingPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if (! in_array($payment->status, ['paid', 'partially_refunded'], true)) {
                throw new DomainException('payment_not_refundable');
            }

            $left = $this->refundable($payment);
            $amount = $amountCents ?? $left;
            if ($amount < 1 || $amount > $left) {
                throw new DomainException('amount_invalid');
            }

            $refund = BillingRefund::query()->create([
                'uuid' => (string) Str::uuid(), 'billing_payment_id' => $payment->id, 'billing_platform_id' => $platform->id,
                'amount_cents' => $amount, 'reason' => $reason, 'status' => BillingRefund::REQUESTED, 'requested_by' => 'platform:'.$platform->code,
            ]);
            $this->audit->record('refund.requested', 'refund', $refund->uuid, 'platform:'.$platform->code, ['payment' => $payment->paystack_reference, 'amount_cents' => $amount]);

            return $refund;
        });
    }

    /** Cents that may still be asked for on this payment. */
    public function refundable(BillingPayment $payment): int
    {
        $open = (int) BillingRefund::query()->where('billing_payment_id', $payment->id)->whereIn('status', [BillingRefund::REQUESTED, BillingRefund::APPROVED])->sum('amount_cents');

        return max(0, $payment->amount_cents - $payment->refunded_cents - $open);
    }

    /** Asks Paystack. On a Paystack error the request goes back to requested with the error, to be approved again. */
    public function approve(BillingRefund $refund, User $by, ?string $note = null): BillingRefund
    {
        if (! $this->gateway->enabled() || ! $this->gate->mayStartPayments()) {
            throw new DomainException('payments_unavailable');
        }

        $payment = $refund->payment;
        // What is left besides this request itself, checked again now, since money may have been refunded meanwhile.
        if ($refund->amount_cents > $this->refundable($payment) + ($refund->status === BillingRefund::REQUESTED ? $refund->amount_cents : 0)) {
            throw new DomainException('amount_invalid');
        }

        // Claimed by a conditional update (no row locks: production may run SQLite): only one approver wins.
        $claimed = BillingRefund::query()->whereKey($refund->id)->where('status', BillingRefund::REQUESTED)->update([
            'status' => BillingRefund::APPROVED, 'decided_by_user_id' => $by->id, 'decided_at' => now(),
            'decision_note' => $note === null ? null : mb_substr(trim($note), 0, 255), 'last_error' => null,
        ]);
        if ($claimed !== 1) {
            throw new DomainException('refund_not_requested');
        }

        try {
            $answer = $this->gateway->refund($payment->paystack_reference, $refund->amount_cents, 'Refund '.$refund->uuid);
        } catch (PaystackException $e) {
            BillingRefund::query()->whereKey($refund->id)->where('status', BillingRefund::APPROVED)->update([
                'status' => BillingRefund::REQUESTED, 'decided_by_user_id' => null, 'decided_at' => null, 'last_error' => mb_substr('Paystack: '.$e->getMessage(), 0, 200),
            ]);
            $this->audit->record('refund.paystack_error', 'refund', $refund->uuid, BillingAudit::user($by), ['transient' => $e->transient]);
            Log::warning('Billing refund was not accepted by Paystack.', ['refund' => $refund->uuid, 'transient' => $e->transient]);

            throw new DomainException('paystack_refused');
        }

        if ($answer['refund_id'] !== null) {
            BillingRefund::query()->whereKey($refund->id)->whereNull('paystack_refund_id')->update(['paystack_refund_id' => $answer['refund_id']]);
        }
        $this->audit->record('refund.approved', 'refund', $refund->uuid, BillingAudit::user($by), ['amount_cents' => $refund->amount_cents, 'paystack_status' => $answer['status']]);

        return $refund->refresh();
    }

    public function reject(BillingRefund $refund, User $by, string $note): BillingRefund
    {
        $note = trim($note);
        if ($note === '') {
            throw new DomainException('note_required');
        }

        $claimed = BillingRefund::query()->whereKey($refund->id)->where('status', BillingRefund::REQUESTED)->update([
            'status' => BillingRefund::REJECTED, 'decided_by_user_id' => $by->id, 'decided_at' => now(), 'decision_note' => mb_substr($note, 0, 255),
        ]);
        if ($claimed !== 1) {
            throw new DomainException('refund_not_requested');
        }
        $this->audit->record('refund.rejected', 'refund', $refund->uuid, BillingAudit::user($by), []);

        return $refund->refresh();
    }

    /**
     * Paystack confirmed a refund of $amount on $payment (called inside the webhook's transaction). Marks the matching approved
     * request processed: by Paystack's refund id, else the oldest approved request of that amount. Returns it, or null when the
     * refund was made outside Finance (it still counts on the payment, and is audited).
     */
    public function processed(BillingPayment $payment, string $refundId, int $amount): ?BillingRefund
    {
        $refund = BillingRefund::query()->where('billing_payment_id', $payment->id)->where('status', BillingRefund::APPROVED)
            ->where(fn ($q) => $q->where('paystack_refund_id', $refundId)->orWhere(fn ($q) => $q->whereNull('paystack_refund_id')->where('amount_cents', $amount)))
            ->orderByRaw('CASE WHEN paystack_refund_id = ? THEN 0 ELSE 1 END', [$refundId])->oldest('id')->first();

        if ($refund !== null) {
            $refund->forceFill(['status' => BillingRefund::PROCESSED, 'processed_at' => now(), 'paystack_refund_id' => $refund->paystack_refund_id ?? $refundId])->save();
        }
        $this->audit->record('refund.processed', 'payment', $payment->paystack_reference, 'paystack', ['amount_cents' => $amount, 'refund' => $refund?->uuid, 'outside_finance' => $refund === null]);

        return $refund;
    }
}
