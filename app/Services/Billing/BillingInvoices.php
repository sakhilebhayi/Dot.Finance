<?php

namespace App\Services\Billing;

use App\Models\Billing\BillingInvoice;
use App\Models\Billing\BillingSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Makes billing invoices (central billing 2e). An invoice copies its lines and totals when made; its number (DB-000001, from the
 * invoice id, so unique and in order) is given only when it is paid: an unpaid checkout never takes a tax invoice number. Issuing the matching document in the seller's ledger (as
 * LicenceInvoicer does for InfoDot licences) follows when InfoDot moves onto v1.
 */
final class BillingInvoices
{
    /** @param  array<string, mixed>  $quote  BillingQuotes::toApi() shape */
    public static function open(BillingSubscription $subscription, array $quote): BillingInvoice
    {
        return BillingInvoice::query()->create([
            'uuid' => (string) Str::uuid(), 'billing_account_id' => $subscription->billing_account_id, 'billing_subscription_id' => $subscription->id,
            'status' => 'open', 'lines' => $quote['lines'], 'subtotal_cents' => $quote['subtotal_cents'], 'vat_cents' => $quote['vat_cents'],
            'total_cents' => $quote['total_cents'], 'currency' => 'ZAR',
        ]);
    }

    /** A renewal bills the same lines again. */
    public static function renewal(BillingSubscription $subscription): BillingInvoice
    {
        $last = $subscription->invoices()->where('status', 'paid')->latest('id')->first() ?? $subscription->invoices()->latest('id')->firstOrFail();

        return self::open($subscription, ['lines' => $last->lines, 'subtotal_cents' => $last->subtotal_cents, 'vat_cents' => $last->vat_cents, 'total_cents' => $last->total_cents]);
    }

    public static function markPaid(BillingInvoice $invoice, CarbonImmutable $paidAt, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $invoice->forceFill(['status' => 'paid', 'paid_at' => $paidAt, 'period_start' => $start, 'period_end' => $end])->save();
        $invoice->forceFill(['number' => 'DB-'.str_pad((string) $invoice->id, 6, '0', STR_PAD_LEFT)])->save();
    }
}
