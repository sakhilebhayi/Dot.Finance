<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Money received, verified with Paystack before it was written. Unique by Paystack reference, so one payment reported twice is kept once.
 *
 * @property int $id
 * @property string $paystack_reference
 * @property int|null $billing_subscription_id
 * @property int|null $billing_invoice_id
 * @property string $kind
 * @property int $amount_cents
 * @property string $currency
 * @property string $status
 * @property int $refunded_cents
 * @property list<string>|null $refund_ids
 * @property Carbon $paid_at
 * @property Carbon $verified_at
 * @property-read BillingSubscription|null $subscription
 */
class BillingPayment extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'refunded_cents' => 'integer', 'refund_ids' => 'array', 'paid_at' => 'datetime', 'verified_at' => 'datetime'];
    }

    /** @return BelongsTo<BillingSubscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(BillingSubscription::class, 'billing_subscription_id');
    }
}
