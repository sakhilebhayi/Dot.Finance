<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Dot platform that may call Billing API v1 (central billing 2b). Its code (mines, infodot, ...) is what every product, account link
 * and event is filed under. A paused platform's signed calls are refused with platform_paused.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $status
 * @property string $api_version
 * @property string|null $webhook_url
 */
class BillingPlatform extends Model
{
    public const ACTIVE = 'active';

    public const PAUSED = 'paused';

    protected $guarded = [];

    /** @return HasMany<BillingPlatformCredential, $this> */
    public function credentials(): HasMany
    {
        return $this->hasMany(BillingPlatformCredential::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }
}
