<?php

namespace App\Models\GigEscrow;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One release (transfer to the earner) or refund (back to the payer) out of a held charge, or a payout (platform transfer, e.g. a
 * partner commission, not tied to a charge), keyed by InfoDot's idempotency key (release_key, refund_key or payout_ref).
 */
class GigEscrowMovement extends Model
{
    public const RELEASE = 'release';

    public const REFUND = 'refund';

    public const PAYOUT = 'payout';

    public const PENDING = 'pending';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const REVERSED = 'reversed';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'needs_review' => 'boolean', 'settled_at' => 'datetime'];
    }

    /** @return BelongsTo<GigEscrowCharge, $this> */
    public function charge(): BelongsTo
    {
        return $this->belongsTo(GigEscrowCharge::class, 'gig_escrow_charge_id');
    }

    /** @return BelongsTo<GigEscrowRecipient, $this> */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(GigEscrowRecipient::class, 'gig_escrow_recipient_id');
    }

    /** The status word InfoDot sees for this movement. */
    public function publicStatus(): string
    {
        return match ($this->status) {
            self::PENDING => match ($this->kind) {
                self::RELEASE => 'releasing',
                self::PAYOUT => 'sending',
                default => 'refunding',
            },
            self::SUCCEEDED => match ($this->kind) {
                self::RELEASE => 'released',
                self::PAYOUT => 'sent',
                default => 'refunded',
            },
            default => $this->status,
        };
    }
}
