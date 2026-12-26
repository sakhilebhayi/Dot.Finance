<?php

namespace App\Models\Purchases;

use App\Models\Concerns\HasLedgerContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How many of one order line came in one delivery.
 *
 * @property int|null $user_id
 * @property int|null $team_id
 */
class PurchaseReceiptLine extends Model
{
    use HasLedgerContext;

    protected $fillable = ['user_id', 'team_id', 'purchase_receipt_id', 'purchase_order_line_id', 'quantity_e4'];

    protected $casts = ['quantity_e4' => 'integer'];

    public function ledgerReferences(): array
    {
        return ['purchase_receipt_id' => PurchaseReceipt::class, 'purchase_order_line_id' => PurchaseOrderLine::class];
    }

    /** @return BelongsTo<PurchaseReceipt, $this> */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(PurchaseReceipt::class, 'purchase_receipt_id');
    }

    /** @return BelongsTo<PurchaseOrderLine, $this> */
    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class, 'purchase_order_line_id');
    }

    public function quantity(): string
    {
        return BillLine::formatQuantity($this->quantity_e4);
    }
}
