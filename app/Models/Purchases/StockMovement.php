<?php

namespace App\Models\Purchases;

use App\Casts\DateOnly;
use App\Models\Concerns\HasLedgerContext;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One change to the count of a stock item: above zero came in, below zero went out. Never edited or removed: a wrong count is put right by
 * counting again, and a wrong delivery by undoing the delivery.
 *
 * @property int|null $user_id
 * @property int|null $team_id
 */
class StockMovement extends Model
{
    use HasLedgerContext;

    /** What each kind is called. The database knows which way each may go. */
    public const KINDS = [
        'opening' => 'Opening count', 'delivery' => 'Delivered', 'delivery_undone' => 'Delivery undone', 'bought' => 'Bought without an order', 'returned' => 'Came back',
        'used' => 'Used', 'sold' => 'Sold', 'damaged' => 'Damaged', 'lost' => 'Lost or stolen', 'count' => 'Counted',
    ];

    /** The kinds a person records by hand. */
    public const OUT = ['used', 'sold', 'damaged', 'lost'];

    public const IN = ['bought', 'returned'];

    protected $fillable = ['user_id', 'team_id', 'stock_item_id', 'kind', 'quantity_e4', 'happened_on', 'purchase_receipt_line_id', 'note', 'created_by', 'client_token'];

    protected $casts = ['quantity_e4' => 'integer', 'happened_on' => DateOnly::class];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A stock movement is never changed.'));
        static::deleting(fn () => throw new LogicException('A stock movement is never removed.'));
    }

    public function ledgerReferences(): array
    {
        return ['stock_item_id' => StockItem::class, 'purchase_receipt_line_id' => PurchaseReceiptLine::class];
    }

    /** @return BelongsTo<StockItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }

    /** @return BelongsTo<PurchaseReceiptLine, $this> */
    public function receiptLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseReceiptLine::class, 'purchase_receipt_line_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function auditLabel(): string
    {
        return 'Stock '.mb_strtolower(self::KINDS[$this->kind] ?? $this->kind).' #'.$this->id;
    }
}
