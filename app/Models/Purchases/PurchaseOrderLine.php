<?php

namespace App\Models\Purchases;

use App\Models\Concerns\HasLedgerContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a purchase request or order: what, how many, and the price expected for one.
 *
 * @property int|null $user_id
 * @property int|null $team_id
 */
class PurchaseOrderLine extends Model
{
    use HasLedgerContext;

    protected $fillable = ['user_id', 'team_id', 'purchase_order_id', 'line_no', 'description', 'quantity_e4', 'unit_price_cents', 'amount_cents'];

    protected $casts = ['line_no' => 'integer', 'quantity_e4' => 'integer', 'unit_price_cents' => 'integer', 'amount_cents' => 'integer'];

    public function ledgerReferences(): array
    {
        return ['purchase_order_id' => PurchaseOrder::class];
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function quantity(): string
    {
        return BillLine::formatQuantity($this->quantity_e4);
    }
}
