<?php

namespace App\Models\Purchases;

use App\Casts\DateOnly;
use App\Models\Concerns\HasLedgerContext;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One delivery against a purchase order: what arrived, when, and who says so. Never edited: a wrong one is undone, with a reason.
 *
 * @property int|null $user_id
 * @property int|null $team_id
 */
class PurchaseReceipt extends Model
{
    use HasLedgerContext;

    protected $fillable = ['user_id', 'team_id', 'purchase_order_id', 'received_on', 'received_by', 'note', 'undone_at', 'undone_by', 'undone_reason', 'client_token'];

    protected $casts = ['received_on' => DateOnly::class, 'undone_at' => 'datetime'];

    public function ledgerReferences(): array
    {
        return ['purchase_order_id' => PurchaseOrder::class];
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    /** @return HasMany<PurchaseReceiptLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseReceiptLine::class)->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function auditLabel(): string
    {
        return 'Goods received #'.$this->id;
    }
}
