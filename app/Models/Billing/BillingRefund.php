<?php

namespace App\Models\Billing;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A refund request (central billing 2g): requested by a platform, approved or rejected by a Finance person with billing.refund.
 * Approval asks Paystack; the payment's refunded amount changes only when Paystack's refund.processed arrives.
 *
 * @property int $id
 * @property string $uuid
 * @property int $billing_payment_id
 * @property int|null $billing_platform_id
 * @property int $amount_cents
 * @property string $reason
 * @property string $status
 * @property string $requested_by
 * @property int|null $decided_by_user_id
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 * @property string|null $paystack_refund_id
 * @property string|null $last_error
 * @property Carbon|null $processed_at
 * @property Carbon|null $created_at
 * @property-read BillingPayment $payment
 * @property-read User|null $decidedBy
 */
class BillingRefund extends Model
{
    public const REQUESTED = 'requested';

    public const APPROVED = 'approved';

    public const PROCESSED = 'processed';

    public const REJECTED = 'rejected';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'decided_at' => 'datetime', 'processed_at' => 'datetime'];
    }

    /** @return BelongsTo<BillingPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(BillingPayment::class, 'billing_payment_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->uuid, 'payment_reference' => $this->payment->paystack_reference, 'amount_cents' => $this->amount_cents,
            'currency' => 'ZAR', 'reason' => $this->reason, 'status' => $this->status, 'decision_note' => $this->decision_note,
            'requested_at' => $this->created_at?->utc()->toIso8601String(), 'decided_at' => $this->decided_at?->utc()->toIso8601String(),
            'processed_at' => $this->processed_at?->utc()->toIso8601String(),
        ];
    }
}
