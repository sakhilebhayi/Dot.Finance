<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Something a platform sells, defined by the platform (central billing 2c): its code starts with the platform's code
 * (mines.allocation.adt). A platform registers it; it can be priced and sold only after Finance approves it.
 *
 * @property int $id
 * @property int $billing_platform_id
 * @property string $code
 * @property string $name
 * @property string $kind
 * @property string $unit
 * @property string $status
 * @property-read BillingPlatform $platform
 */
class BillingProduct extends Model
{
    public const KINDS = ['seat', 'allocation', 'plan', 'one_off'];

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const RETIRED = 'retired';

    protected $guarded = [];

    /** @return BelongsTo<BillingPlatform, $this> */
    public function platform(): BelongsTo
    {
        return $this->belongsTo(BillingPlatform::class, 'billing_platform_id');
    }

    /** @return HasMany<BillingPrice, $this> */
    public function prices(): HasMany
    {
        return $this->hasMany(BillingPrice::class);
    }
}
