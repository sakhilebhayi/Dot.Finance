<?php

namespace App\Services\Purchases;

use App\Models\Purchases\BillLine;
use App\Models\Purchases\PurchaseOrder;
use App\Models\Purchases\PurchaseReceipt;
use App\Models\User;
use App\Support\Ledger\LedgerContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Goods arriving against an order, in one delivery or several. More than was ordered may be recorded, because it happens: the order page and
 * the bill say so. Nothing is posted to the ledger. A line the business counts as stock is
 * counted in the same transaction (StockKeeping). Who may call this is PurchaseOrderPolicy's job.
 */
final class PurchaseReceiving
{
    public function __construct(private readonly StockKeeping $stock) {}

    /** @param array{received_on: string, note?: ?string, client_token?: ?string, quantities: array<int|string, mixed>} $data quantities by order line id */
    public function record(User $by, PurchaseOrder $order, array $data): PurchaseReceipt
    {
        return $this->locked($order, function (PurchaseOrder $locked) use ($by, $data) {
            $token = $data['client_token'] ?? null;
            $existing = $token ? PurchaseReceipt::query()->where('purchase_order_id', $locked->id)->where('client_token', $token)->first() : null;
            if ($existing !== null) {
                return $existing; // the form was sent twice: one delivery
            }

            $on = CarbonImmutable::parse($data['received_on']);
            if ($locked->ordered_on !== null && $on->toDateString() < $locked->ordered_on->toDateString()) {
                throw new PurchasesException('Goods cannot arrive before they were ordered.', 'bad_date');
            }

            $rows = [];
            foreach ($locked->lines as $line) {
                $typed = trim((string) ($data['quantities'][$line->id] ?? ''));
                if ($typed === '' || preg_match('/^0+(\.0+)?$/', $typed) === 1) {
                    continue;
                }
                try {
                    $rows[] = ['purchase_order_line_id' => $line->id, 'quantity_e4' => BillLine::parseQuantity($typed)];
                } catch (\InvalidArgumentException) {
                    throw new PurchasesException("Line {$line->line_no}: say how many arrived, as a number.", 'line');
                }
            }
            if ($rows === []) {
                throw new PurchasesException('Say how many arrived of at least one line.', 'empty');
            }

            $owner = $locked->ledgerContext()->ownerAttributes();
            $receipt = PurchaseReceipt::query()->create($owner + [
                'purchase_order_id' => $locked->id, 'received_on' => $on->toDateString(), 'received_by' => $by->id, 'note' => $data['note'] ?? null, 'client_token' => $token,
            ]);
            foreach ($rows as $row) {
                $receipt->lines()->create($owner + $row);
            }
            $this->stock->delivered($by, $receipt);

            return $receipt;
        });
    }

    public function undo(User $by, PurchaseOrder $order, int $receiptId, string $reason): PurchaseReceipt
    {
        return $this->locked($order, function (PurchaseOrder $locked) use ($by, $receiptId, $reason) {
            $receipt = PurchaseReceipt::query()->where('purchase_order_id', $locked->id)->findOrFail($receiptId);
            if ($receipt->undone_at === null) {
                $receipt->fill(['undone_at' => now(), 'undone_by' => $by->id, 'undone_reason' => mb_substr(trim($reason), 0, 255)])->save();
                $this->stock->deliveryUndone($by, $receipt);
            }

            return $receipt;
        });
    }

    /** @param callable(PurchaseOrder): PurchaseReceipt $do */
    private function locked(PurchaseOrder $order, callable $do): PurchaseReceipt
    {
        return LedgerContext::run($order->ledgerContext(), fn () => DB::transaction(function () use ($order, $do) {
            $locked = PurchaseOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'ordered') {
                throw new PurchasesException('Deliveries can only be changed while the order is open.', 'bad_state');
            }

            return $do($locked);
        }));
    }
}
