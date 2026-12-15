<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One version of a product's price for one interval. Never edited once approved: a change is a new version. valid_to is set on the
 * old version when a newer one is approved.
 *
 * @property int $id
 * @property int $billing_product_id
 * @property string $interval
 * @property int $version
 * @property int $amount_cents
 * @property string $currency
 * @property bool $vat_inclusive
 * @property Carbon|null $valid_from
 * @property Carbon|null $valid_to
 * @property string $status
 * @property string $proposed_by
 * @property string|null $approved_by
 * @property Carbon|null $approved_at
 * @property string|null $note
 * @property-read BillingProduct $product
 */
class BillingPrice extends Model
{
    public const INTERVALS = ['month', 'year', 'once'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'version' => 'integer', 'vat_inclusive' => 'boolean', 'valid_from' => 'datetime', 'valid_to' => 'datetime', 'approved_at' => 'datetime'];
    }

    /** @return BelongsTo<BillingProduct, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(BillingProduct::class, 'billing_product_id');
    }

    /** @return array<string, mixed> the shape platforms see */
    public function toApi(): array
    {
        return [
            'price_id' => $this->id, 'product' => $this->product->code, 'interval' => $this->interval, 'version' => $this->version,
            'amount_cents' => $this->amount_cents, 'currency' => $this->currency, 'vat_inclusive' => $this->vat_inclusive,
            'valid_from' => $this->valid_from?->utc()->toIso8601String(), 'valid_to' => $this->valid_to?->utc()->toIso8601String(),
        ];
    }
}
