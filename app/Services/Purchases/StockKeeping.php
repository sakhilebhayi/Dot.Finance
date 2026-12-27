<?php

namespace App\Services\Purchases;

use App\Models\Purchases\BillLine;
use App\Models\Purchases\PurchaseOrder;
use App\Models\Purchases\PurchaseOrderLine;
use App\Models\Purchases\PurchaseReceipt;
use App\Models\Purchases\PurchaseReceiptLine;
use App\Models\Purchases\StockItem;
use App\Models\Purchases\StockMovement;
use App\Models\User;
use App\Support\Ledger\LedgerContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every change to a stock count. A count is the sum of its movements; nothing is posted to the ledger.
 *
 *   saveItem        a thing to keep count of, with how many there are to begin with
 *   move            something was used, sold, damaged, lost, bought without an order, or came back
 *   count           someone counted: the difference becomes a movement
 *   assignLines     what becomes of the goods on an order's lines; what already arrived is counted then
 *   delivered       goods arrived on an order (inside the receiving transaction)
 *   deliveryUndone  a delivery was wrong; the count may fall below nothing, which says a count is needed
 *
 * Who may call each is StockItemPolicy's job, or PurchaseOrderPolicy's for an order.
 */
final class StockKeeping
{
    /** @param array{name: string, code?: ?string, unit: string, low_at?: ?string, kept_at?: ?string, opening?: ?string, client_token?: ?string} $data */
    public function saveItem(LedgerContext $context, User $by, array $data, ?StockItem $item = null): StockItem
    {
        return LedgerContext::run($context, function () use ($context, $by, $data, $item) {
            $token = $item === null ? ($data['client_token'] ?? null) : null;
            if ($token && ($existing = StockItem::query()->where('client_token', $token)->first())) {
                return $existing; // the form was sent twice: one item
            }

            $code = trim((string) ($data['code'] ?? ''));
            $fields = [
                'name' => trim($data['name']), 'code' => $code === '' ? null : $code, 'unit' => trim($data['unit']),
                'low_at_e4' => $this->quantity($data['low_at'] ?? null), 'kept_at' => trim((string) ($data['kept_at'] ?? '')) ?: null,
            ];
            foreach (array_filter(['name' => $fields['name'], 'code' => $fields['code']]) as $column => $value) {
                if (StockItem::query()->whereRaw("LOWER({$column}) = ?", [mb_strtolower($value)])->when($item, fn ($q) => $q->whereKeyNot($item->id))->exists()) {
                    throw new PurchasesException("There is already a stock item with the {$column} {$value}.", 'duplicate');
                }
            }

            try {
                return DB::transaction(function () use ($context, $by, $data, $item, $token, $fields) {
                    if ($item !== null) {
                        $item->fill($fields)->save();

                        return $item;
                    }

                    $new = StockItem::query()->create($context->ownerAttributes() + $fields + ['created_by' => $by->id, 'client_token' => $token]);
                    $opening = $this->quantity($data['opening'] ?? null) ?? 0;
                    if ($opening > 0) {
                        $this->write($new, $by, 'opening', $opening, now()->toDateString());
                    }

                    return $new;
                });
            } catch (UniqueConstraintViolationException $e) {
                return ($token ? StockItem::query()->where('client_token', $token)->first() : null)
                    ?? throw new PurchasesException('There is already a stock item with that name or code.', 'duplicate');
            }
        });
    }

    public function setActive(StockItem $item, bool $active): void
    {
        $this->locked($item, fn (StockItem $locked) => $locked->fill(['is_active' => $active])->save());
    }

    /** @param array{kind: string, quantity: string, happened_on: string, note?: ?string, client_token?: ?string} $data */
    public function move(User $by, StockItem $item, array $data): StockMovement
    {
        if (! in_array($data['kind'], [...StockMovement::IN, ...StockMovement::OUT], true)) {
            throw new PurchasesException('Say what happened to it.', 'kind');
        }
        $quantity = $this->quantity($data['quantity']) ?? 0;
        if ($quantity <= 0) {
            throw new PurchasesException('Say how many, above zero.', 'quantity');
        }

        return $this->locked($item, function (StockItem $locked) use ($by, $data, $quantity) {
            if ($existing = $this->sent($locked, $data['client_token'] ?? null)) {
                return $existing;
            }

            $out = in_array($data['kind'], StockMovement::OUT, true);
            $onHand = $locked->onHandE4();
            if ($out && $quantity > $onHand) {
                throw new PurchasesException('Only '.$locked->amount(max(0, $onHand)).' on record. If there are more on the shelf, record a count first.', 'too_many');
            }

            return $this->write($locked, $by, $data['kind'], $out ? -$quantity : $quantity, $data['happened_on'], $data['note'] ?? null, $data['client_token'] ?? null);
        });
    }

    /** What someone counted, against what is on record when it is saved. A count that agrees is kept too: it says someone looked. */
    public function count(User $by, StockItem $item, string $counted, ?string $note = null, ?string $token = null): StockMovement
    {
        $quantity = $this->quantity($counted);
        if ($quantity === null) {
            throw new PurchasesException('Say how many you counted. Nothing left is 0.', 'quantity');
        }

        return $this->locked($item, fn (StockItem $locked) => $this->sent($locked, $token)
            ?? $this->write($locked, $by, 'count', $quantity - $locked->onHandE4(), now()->toDateString(), $note, $token));
    }

    /**
     * Say what becomes of the goods on some lines of an order. A line whose goods are already counted keeps its item: undo the delivery first.
     *
     * @param  array<int|string, string|null>  $choices  by order line id: '' (not kept count of), 'equipment', or a stock item's id
     */
    public function assignLines(User $by, PurchaseOrder $order, array $choices): void
    {
        LedgerContext::run($order->ledgerContext(), fn () => DB::transaction(function () use ($by, $order, $choices) {
            $locked = PurchaseOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['approved', 'ordered', 'closed'], true)) {
                throw new PurchasesException('This can be said once the request is approved.', 'bad_state');
            }

            foreach ($locked->lines as $line) {
                if (! array_key_exists($line->id, $choices)) {
                    continue;
                }
                $choice = trim((string) $choices[$line->id]);
                $itemId = ctype_digit($choice) ? (int) $choice : null;
                $goesTo = $itemId !== null ? 'stock' : ($choice === 'equipment' ? 'equipment' : null);
                if ($line->goes_to === $goesTo && $line->stock_item_id === $itemId) {
                    continue;
                }

                $arrived = PurchaseReceiptLine::query()->where('purchase_order_line_id', $line->id)->whereHas('receipt', fn ($q) => $q->whereNull('undone_at'))->with('receipt')->get();
                if ($line->goes_to === 'stock' && $arrived->isNotEmpty()) {
                    throw new PurchasesException("Line {$line->line_no} is already counted in stock. Undo its delivery before changing where it goes.", 'counted');
                }
                if ($itemId !== null && ! StockItem::query()->whereKey($itemId)->where('is_active', true)->exists()) {
                    throw new PurchasesException('Choose one of your stock items.', 'item');
                }

                $line->fill(['goes_to' => $goesTo, 'stock_item_id' => $itemId, 'equipment_uuid' => $line->equipment_uuid ?? ($goesTo === 'equipment' ? (string) Str::uuid() : null)])->save();
                foreach ($arrived as $row) {
                    $this->countIn($by, $line, $row, $row->receipt);
                }
            }
        }));
    }

    /** Called by PurchaseReceiving, inside its transaction. A line that is not kept count of changes nothing. */
    public function delivered(User $by, PurchaseReceipt $receipt): void
    {
        foreach ($receipt->lines()->with('orderLine')->get() as $row) {
            $this->countIn($by, $row->orderLine, $row, $receipt);
        }
    }

    /** Called by PurchaseReceiving, inside its transaction: takes back exactly what that delivery added. */
    public function deliveryUndone(User $by, PurchaseReceipt $receipt): void
    {
        $added = StockMovement::query()->where('kind', 'delivery')->whereIn('purchase_receipt_line_id', $receipt->lines()->pluck('id'))->with('item')->get();
        foreach ($added as $movement) {
            $this->write($movement->item, $by, 'delivery_undone', -$movement->quantity_e4, now()->toDateString(), $receipt->undone_reason, null, $movement->purchase_receipt_line_id);
        }
    }

    private function countIn(User $by, PurchaseOrderLine $line, PurchaseReceiptLine $row, PurchaseReceipt $receipt): void
    {
        if ($line->goes_to === 'stock') {
            $this->write(StockItem::query()->whereKey($line->stock_item_id)->firstOrFail(), $by, 'delivery', $row->quantity_e4, $receipt->received_on->toDateString(), null, null, $row->id);
        }
    }

    private function write(StockItem $item, User $by, string $kind, int $quantityE4, string $on, ?string $note = null, ?string $token = null, ?int $receiptLineId = null): StockMovement
    {
        return StockMovement::query()->create($item->ledgerContext()->ownerAttributes() + [
            'stock_item_id' => $item->id, 'kind' => $kind, 'quantity_e4' => $quantityE4, 'happened_on' => CarbonImmutable::parse($on)->toDateString(),
            'purchase_receipt_line_id' => $receiptLineId, 'note' => trim((string) $note) === '' ? null : mb_substr(trim((string) $note), 0, 255), 'created_by' => $by->id, 'client_token' => $token,
        ]);
    }

    private function sent(StockItem $item, ?string $token): ?StockMovement
    {
        return $token ? StockMovement::query()->where('stock_item_id', $item->id)->where('client_token', $token)->first() : null;
    }

    /** Ten-thousandths of what was typed; null when nothing was. Nought is a real answer to "how many did you count". */
    private function quantity(?string $typed): ?int
    {
        $typed = trim((string) $typed);
        if ($typed === '') {
            return null;
        }
        if (preg_match('/^\d{1,8}(\.\d{1,4})?$/', $typed) !== 1) {
            throw new PurchasesException('Type how many as a number, for example 12 or 2.5.', 'quantity');
        }

        return (float) $typed === 0.0 ? 0 : BillLine::parseQuantity($typed);
    }

    /**
     * @template T
     *
     * @param  callable(StockItem): T  $do
     * @return T
     */
    private function locked(StockItem $item, callable $do): mixed
    {
        return LedgerContext::run($item->ledgerContext(), fn () => DB::transaction(fn () => $do(StockItem::query()->whereKey($item->getKey())->lockForUpdate()->firstOrFail())));
    }
}
