<?php

namespace App\Models\Purchases;

use App\Models\Concerns\HasLedgerContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Something the business keeps count of. How many there are is the sum of its movements (StockKeeping), never a number typed over another.
 *
 * @property int|null $user_id
 * @property int|null $team_id
 * @property int|string|null $on_hand_e4 only when loaded by scopeWithOnHand
 */
class StockItem extends Model
{
    use HasLedgerContext;

    protected $fillable = ['user_id', 'team_id', 'name', 'code', 'unit', 'low_at_e4', 'kept_at', 'is_active', 'created_by', 'client_token'];

    protected $casts = ['low_at_e4' => 'integer', 'is_active' => 'boolean'];

    protected $attributes = ['is_active' => true];

    /** Whether the business can keep stock at all (config/purchases.php, off until the owner says so). */
    public static function enabled(): bool
    {
        return (bool) config('purchases.stock.enabled');
    }

    /** @return HasMany<StockMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class)->orderByDesc('happened_on')->orderByDesc('id');
    }

    /** @param Builder<StockItem> $query */
    public function scopeWithOnHand(Builder $query): void
    {
        $query->withSum('movements as on_hand_e4', 'quantity_e4');
    }

    /** At or under the level the business set, or below nothing at all, which means a count is needed. @param Builder<StockItem> $query */
    public function scopeRunningLow(Builder $query): void
    {
        $onHand = '(SELECT COALESCE(SUM(m.quantity_e4), 0) FROM stock_movements m WHERE m.stock_item_id = stock_items.id)';
        $query->where('is_active', true)->where(fn (Builder $q) => $q->whereRaw("{$onHand} <= low_at_e4")->orWhereRaw("{$onHand} < 0"));
    }

    public function onHandE4(): int
    {
        return array_key_exists('on_hand_e4', $this->attributes) ? (int) $this->attributes['on_hand_e4'] : (int) $this->movements()->sum('quantity_e4');
    }

    public function isLow(): bool
    {
        return $this->onHandE4() < 0 || ($this->low_at_e4 !== null && $this->onHandE4() <= $this->low_at_e4);
    }

    /** "12.5 kg" */
    public function amount(int $quantityE4): string
    {
        return ($quantityE4 < 0 ? '-' : '').BillLine::formatQuantity(abs($quantityE4)).' '.$this->unit;
    }

    public function auditLabel(): string
    {
        return 'Stock item '.$this->name;
    }
}
