<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One signing key of a platform. At most two unrevoked keys per platform, so a key can be rotated without downtime: make the new one,
 * move the platform to it, revoke the old one. The secret is encrypted at rest, hidden from serialisation and never logged.
 *
 * @property int $id
 * @property int $billing_platform_id
 * @property string $key_id
 * @property string $secret
 * @property Carbon|null $last_used_at
 * @property Carbon|null $revoked_at
 * @property-read BillingPlatform $platform
 */
class BillingPlatformCredential extends Model
{
    protected $guarded = [];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** @return BelongsTo<BillingPlatform, $this> */
    public function platform(): BelongsTo
    {
        return $this->belongsTo(BillingPlatform::class, 'billing_platform_id');
    }
}
