<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A bill for one period of a subscription. Its lines are copied in when it is made, so a later price change never alters it. Open until
 * paid; once paid it is never edited (corrections are credit notes, 2g).
 *
 * @property int $id
 * @property string $uuid
 * @property string|null $number
 * @property int $billing_account_id
 * @property int $billing_subscription_id
 * @property string $status
 * @property list<array<string, mixed>> $lines
 * @property int $subtotal_cents
 * @property int $vat_cents
 * @property int $total_cents
 * @property string $currency
 * @property Carbon|null $period_start
 * @property Carbon|null $period_end
 * @property Carbon|null $paid_at
 */
class BillingInvoice extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['lines' => 'array', 'subtotal_cents' => 'integer', 'vat_cents' => 'integer', 'total_cents' => 'integer', 'period_start' => 'datetime', 'period_end' => 'datetime', 'paid_at' => 'datetime'];
    }

    /** @return BelongsTo<BillingSubscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(BillingSubscription::class, 'billing_subscription_id');
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->uuid, 'number' => $this->number, 'status' => $this->status, 'lines' => $this->lines,
            'subtotal_cents' => $this->subtotal_cents, 'vat_cents' => $this->vat_cents, 'total_cents' => $this->total_cents, 'currency' => $this->currency,
            'period_start' => $this->period_start?->utc()->toIso8601String(), 'period_end' => $this->period_end?->utc()->toIso8601String(), 'paid_at' => $this->paid_at?->utc()->toIso8601String(),
        ];
    }
}
