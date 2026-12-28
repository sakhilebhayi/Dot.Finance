<?php

namespace App\Services\Purchases;

use App\Models\Purchases\PurchaseOrder;
use App\Models\Shared\Party;
use App\Services\Sales\DocumentRenderer;
use App\Support\Ledger\LedgerContext;
use App\Support\OutgoingMail;
use Illuminate\Support\Str;

/** The order as a PDF, drawn from the details both sides had on the day it was ordered. */
final class PurchaseOrderRenderer
{
    public function __construct(private readonly DocumentRenderer $documents) {}

    /** @return array{buyer_snapshot: array<string, mixed>, supplier_snapshot: array<string, mixed>} */
    public function snapshots(LedgerContext $context, Party $supplier): array
    {
        return ['buyer_snapshot' => $this->documents->letterhead($context)['business'], 'supplier_snapshot' => $this->documents->partyDetails($supplier)];
    }

    /** Where this business usually receives things: its own address, to start from. */
    public function deliveryAddress(LedgerContext $context): string
    {
        return implode("\n", $this->documents->letterhead($context)['business']['address'] ?? []);
    }

    public function html(PurchaseOrder $order): string
    {
        $letterhead = $this->documents->letterhead($order->ledgerContext());

        return view('purchases.orders.print', [
            'order' => $order, 'lines' => $order->lines()->get(), 'buyer' => $order->buyer_snapshot ?? [], 'supplier' => $order->supplier_snapshot ?? [],
            'business' => $this->businessName($order), 'logo' => $letterhead['logo'], 'brand' => $letterhead['brand'], 'pdf' => true,
        ])->render();
    }

    public function pdf(PurchaseOrder $order): string
    {
        return $this->documents->toPdf($this->html($order));
    }

    public function filename(PurchaseOrder $order): string
    {
        return Str::slug($order->number.' purchase order').'.pdf';
    }

    /** The name to order under: the business details, else the company's own name. */
    public function businessName(PurchaseOrder $order): string
    {
        $buyer = $order->buyer_snapshot ?? [];

        return ($buyer['name'] ?? null) ?: ($buyer['trading_name'] ?? null) ?: ($order->ledgerContext()->team()->name ?? $order->orderer->name ?? 'The buyer');
    }

    /** Where the supplier's reply goes: the address the business gives now, else the one the order was made with. */
    public function replyAddress(PurchaseOrder $order): ?string
    {
        return OutgoingMail::replyAddress($order->ledgerContext()) ?? (($order->buyer_snapshot['email'] ?? null) ?: null);
    }
}
