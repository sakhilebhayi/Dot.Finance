<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a subscription: a product, how many, and the price version it was sold at.
 *
 * @property int $id
 * @property int $billing_subscription_id
 * @property int $billing_product_id
 * @property int $billing_price_id
 * @property int $quantity
 * @property int $unit_cents
 * @property int $line_cents
 * @property-read BillingProduct $product
 * @property-read BillingPrice $price
 */
class BillingSubscriptionItem extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'unit_cents' => 'integer', 'line_cents' => 'integer'];
    }

    /** @return BelongsTo<BillingProduct, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(BillingProduct::class, 'billing_product_id');
    }

    /** @return BelongsTo<BillingPrice, $this> */
    public function price(): BelongsTo
    {
        return $this->belongsTo(BillingPrice::class, 'billing_price_id');
    }
}
