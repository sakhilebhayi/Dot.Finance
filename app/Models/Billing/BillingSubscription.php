<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A business's purchase on one platform, with lines (central billing 2e). Status: pending (checkout started), active, past_due (a
 * renewal failed), cancelled (no further renewals; paid to the period end), ended, abandoned (Paystack could not start the checkout).
 *
 * @property int $id
 * @property string $uuid
 * @property int $billing_account_id
 * @property int $billing_platform_id
 * @property string $status
 * @property string $interval
 * @property int $total_cents
 * @property string $currency
 * @property string|null $customer_email
 * @property Carbon|null $current_period_start
 * @property Carbon|null $current_period_end
 * @property bool $cancel_at_period_end
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $suspended_at
 * @property string|null $paystack_reference
 * @property string|null $paystack_plan_code
 * @property string|null $paystack_customer_code
 * @property string|null $paystack_subscription_code
 * @property string|null $paystack_email_token
 * @property string|null $checkout_url
 * @property string|null $return_url
 * @property bool $needs_review
 * @property-read BillingAccount $account
 * @property-read BillingPlatform $platform
 */
class BillingSubscription extends Model
{
    public const PENDING = 'pending';

    public const ACTIVE = 'active';

    public const PAST_DUE = 'past_due';

    public const CANCELLED = 'cancelled';

    public const ENDED = 'ended';

    public const ABANDONED = 'abandoned';

    protected $guarded = [];

    protected $hidden = ['customer_email', 'paystack_email_token', 'checkout_url'];

    protected function casts(): array
    {
        return [
            'total_cents' => 'integer', 'current_period_start' => 'datetime', 'current_period_end' => 'datetime', 'cancelled_at' => 'datetime', 'suspended_at' => 'datetime',
            'cancel_at_period_end' => 'boolean', 'needs_review' => 'boolean', 'customer_email' => 'encrypted', 'paystack_email_token' => 'encrypted',
        ];
    }

    /** @return BelongsTo<BillingAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(BillingAccount::class, 'billing_account_id');
    }

    /** @return BelongsTo<BillingPlatform, $this> */
    public function platform(): BelongsTo
    {
        return $this->belongsTo(BillingPlatform::class, 'billing_platform_id');
    }

    /** @return HasMany<BillingSubscriptionItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(BillingSubscriptionItem::class);
    }

    /** @return HasMany<BillingInvoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(BillingInvoice::class);
    }

    /** @return array<string, mixed> what the platform sees */
    public function toApi(): array
    {
        return [
            'id' => $this->uuid, 'account' => $this->account->uuid, 'status' => $this->status, 'interval' => $this->interval,
            'total_cents' => $this->total_cents, 'currency' => $this->currency, 'cancel_at_period_end' => $this->cancel_at_period_end,
            'current_period_start' => $this->current_period_start?->utc()->toIso8601String(), 'current_period_end' => $this->current_period_end?->utc()->toIso8601String(),
            'items' => $this->items->map(fn (BillingSubscriptionItem $i) => ['product' => $i->product->code, 'quantity' => $i->quantity, 'unit_cents' => $i->unit_cents, 'price_version' => $i->price->version])->values()->all(),
        ];
    }
}
