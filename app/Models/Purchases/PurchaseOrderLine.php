<?php

namespace App\Models\Purchases;

use App\Models\Concerns\HasLedgerContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a purchase request or order: what, how many, and the price expected for one. `goes_to` says what becomes of the goods: 'stock'
 * (counted, as stock_item_id), 'equipment' (kept, never counted), or null.
 *
 * @property int|null $user_id
 * @property int|null $team_id
 * @property string|null $goes_to
 * @property int|null $stock_item_id
 * @property string|null $equipment_uuid the reference Dot.Assets keeps, given once when the line is marked as equipment
 */
class PurchaseOrderLine extends Model
{
    use HasLedgerContext;

    protected $fillable = ['user_id', 'team_id', 'purchase_order_id', 'line_no', 'description', 'quantity_e4', 'unit_price_cents', 'amount_cents', 'goes_to', 'stock_item_id', 'equipment_uuid'];

    protected $casts = ['line_no' => 'integer', 'quantity_e4' => 'integer', 'unit_price_cents' => 'integer', 'amount_cents' => 'integer', 'stock_item_id' => 'integer'];

    public function ledgerReferences(): array
    {
        return ['purchase_order_id' => PurchaseOrder::class, 'stock_item_id' => StockItem::class];
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    /** @return BelongsTo<StockItem, $this> */
    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class);
    }

    public function quantity(): string
    {
        return BillLine::formatQuantity($this->quantity_e4);
    }
}
