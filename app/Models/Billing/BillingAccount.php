<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The billed party: one business, by its InfoDot company uuid (central billing 2d). Platforms know it by `uuid`, never by the row id.
 * The billing email is encrypted at rest and never shown to a platform.
 *
 * @property int $id
 * @property string $uuid
 * @property string $infodot_company_uuid
 * @property string $name
 * @property string|null $billing_email
 * @property string|null $vat_number
 * @property string|null $paystack_customer_code
 * @property string $status
 */
class BillingAccount extends Model
{
    protected $guarded = [];

    protected $hidden = ['billing_email', 'paystack_customer_code'];

    protected function casts(): array
    {
        return ['billing_email' => 'encrypted'];
    }

    /** @return BelongsToMany<BillingPlatform, $this> */
    public function platforms(): BelongsToMany
    {
        return $this->belongsToMany(BillingPlatform::class, 'billing_account_platforms')->withTimestamps();
    }

    /** @return HasMany<BillingAccountAdmin, $this> */
    public function admins(): HasMany
    {
        return $this->hasMany(BillingAccountAdmin::class);
    }

    public function isLinkedTo(BillingPlatform $platform): bool
    {
        return $this->platforms()->whereKey($platform->id)->exists();
    }

    /** @return array<string, mixed> what a platform sees */
    public function toApi(): array
    {
        return ['id' => $this->uuid, 'company_uuid' => $this->infodot_company_uuid, 'status' => $this->status];
    }
}
