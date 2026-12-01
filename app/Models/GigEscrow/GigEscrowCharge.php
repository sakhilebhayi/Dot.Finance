<?php

namespace App\Models\GigEscrow;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One held gig payment (R-76). Amounts in cents. */
class GigEscrowCharge extends Model
{
    public const PENDING = 'pending';

    public const PAID = 'paid';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'price_cents' => 'integer', 'fee_cents' => 'integer', 'total_cents' => 'integer', 'paid_cents' => 'integer',
            'paid_at' => 'datetime', 'cancelled_at' => 'datetime', 'needs_review' => 'boolean',
        ];
    }

    /** @return HasMany<GigEscrowMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(GigEscrowMovement::class);
    }

    /** Cents committed to releases and refunds that have not failed (pending counts: the money is reserved). */
    public function committedCents(?string $kind = null): int
    {
        return (int) $this->movements()->whereIn('status', [GigEscrowMovement::PENDING, GigEscrowMovement::SUCCEEDED])
            ->when($kind !== null, fn ($q) => $q->where('kind', $kind))->sum('amount_cents');
    }
}
