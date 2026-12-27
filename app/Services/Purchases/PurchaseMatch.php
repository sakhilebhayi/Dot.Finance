<?php

namespace App\Services\Purchases;

use App\Models\Purchases\Bill;
use App\Models\Purchases\BillLine;
use App\Models\Purchases\PurchaseOrder;
use App\Models\Purchases\PurchaseReceiptLine;
use App\Support\Ledger\LedgerContext;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * Compares what was ordered, what arrived and what was billed, line by line. It only reports: a difference never stops a bill, because the
 * supplier may be right, but whoever sends the bill on and whoever approves it is shown every one.
 */
final class PurchaseMatch
{
    /** A bill counts against its order from the moment it is sent on. A draft is not yet a claim, and a void bill no longer is. */
    private const COUNTED = ['awaiting_approval', 'approved', 'open', 'partially_paid', 'paid'];

    /** @return array<int, array{received: int, billed: int}> by order line id, in ten-thousandths */
    public function progress(PurchaseOrder $order, ?Bill $except = null): array
    {
        return LedgerContext::run($order->ledgerContext(), function () use ($order, $except) {
            $received = PurchaseReceiptLine::query()
                ->whereHas('receipt', fn ($q) => $q->where('purchase_order_id', $order->id)->whereNull('undone_at'))
                ->selectRaw('purchase_order_line_id, SUM(quantity_e4) AS n')->groupBy('purchase_order_line_id')->pluck('n', 'purchase_order_line_id');
            $billed = BillLine::query()->whereNotNull('purchase_order_line_id')
                ->whereHas('bill', fn ($q) => $q->where('purchase_order_id', $order->id)->where('kind', 'bill')->whereIn('status', self::COUNTED)->when($except, fn ($w) => $w->whereKeyNot($except->id)))
                ->selectRaw('purchase_order_line_id, SUM(quantity_e4) AS n')->groupBy('purchase_order_line_id')->pluck('n', 'purchase_order_line_id');

            $out = [];
            foreach ($order->lines as $line) {
                $out[$line->id] = ['received' => (int) ($received[$line->id] ?? 0), 'billed' => (int) ($billed[$line->id] ?? 0)];
            }

            return $out;
        });
    }

    /**
     * The lines a new bill for this order starts with: what has arrived and is not billed yet. When nothing has been recorded as arrived, what
     * was ordered and is not billed yet.
     *
     * @return list<array{purchase_order_line_id: int, description: string, quantity: string, unit_price: string}>
     */
    public function billLines(PurchaseOrder $order): array
    {
        $progress = $this->progress($order);
        $anyReceived = array_sum(array_column($progress, 'received')) > 0;
        $out = [];

        foreach ($order->lines as $line) {
            $left = ($anyReceived ? $progress[$line->id]['received'] : $line->quantity_e4) - $progress[$line->id]['billed'];
            if ($left > 0) {
                $out[] = ['purchase_order_line_id' => $line->id, 'description' => $line->description, 'quantity' => BillLine::formatQuantity($left), 'unit_price' => Money::toDecimalString($line->unit_price_cents)];
            }
        }

        return $out;
    }

    /** What is different about this bill, in plain sentences. Empty when it agrees with the order and the deliveries. @return list<string> */
    public function differences(Bill $bill): array
    {
        if ($bill->purchase_order_id === null || $bill->isCreditNote() || ! PurchaseOrder::enabled()) {
            return [];
        }

        return LedgerContext::run($bill->ledgerContext(), function () use ($bill) {
            $order = PurchaseOrder::query()->with('lines')->find($bill->purchase_order_id);
            if ($order === null) {
                return [];
            }

            $progress = $this->progress($order, $bill);
            $out = [];
            $comparable = true;
            if ($order->status === 'cancelled') {
                $out[] = 'The order was cancelled.';
            }
            if ($order->currency !== $bill->currency) {
                $out[] = "The order was in {$order->currency} and the bill is in {$bill->currency}, so prices are not compared.";
                $comparable = false;
            } elseif ($order->tax_inclusive !== $bill->tax_inclusive) {
                $out[] = 'The order\'s prices '.($order->tax_inclusive ? 'include' : 'exclude').' VAT and the bill\'s '.($bill->tax_inclusive ? 'include' : 'exclude').' it, so prices are not compared.';
                $comparable = false;
            }

            /** @var Collection<int, BillLine> $lines */
            $lines = $bill->lines;
            $byLine = $lines->groupBy(fn (BillLine $l) => (int) $l->purchase_order_line_id);
            foreach ($byLine->get(0, collect()) as $extra) {
                $out[] = "“{$extra->description}” is not on the order.";
            }

            foreach ($order->lines as $line) {
                $rows = $byLine->get($line->id, collect());
                if ($rows->isEmpty()) {
                    continue; // a bill may cover part of an order
                }
                $name = "“{$line->description}”";
                $now = (int) $rows->sum('quantity_e4');
                $before = $progress[$line->id]['billed'];
                $received = $progress[$line->id]['received'];
                $also = $before > 0 ? ', after '.BillLine::formatQuantity($before).' on earlier bills' : '';

                if ($now + $before > $received) {
                    $out[] = "{$name}: ".BillLine::formatQuantity($now).' billed'.$also.', but '.($received === 0 ? 'none are' : 'only '.BillLine::formatQuantity($received).' '.($received === 10_000 ? 'is' : 'are')).' recorded as arrived.';
                }
                if ($now + $before > $line->quantity_e4) {
                    $out[] = "{$name}: ".BillLine::formatQuantity($now).' billed'.$also.', but '.$line->quantity().' ordered.';
                }
                if ($comparable) {
                    foreach ($rows as $row) {
                        $price = Money::mulDivRound($row->unit_price_cents, 10_000 - $row->discount_bp, 10_000);
                        if ($price !== $line->unit_price_cents) {
                            $out[] = "{$name}: billed at ".Money::format($price, $bill->currency).' each, ordered at '.Money::format($line->unit_price_cents, $order->currency).'.';
                        }
                    }
                }
            }

            return $out;
        });
    }
}
