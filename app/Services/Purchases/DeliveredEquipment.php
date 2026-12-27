<?php

namespace App\Services\Purchases;

use App\Models\Purchases\PurchaseOrder;
use App\Models\Purchases\PurchaseOrderLine;
use App\Models\Purchases\PurchaseReceipt;
use App\Models\Purchases\PurchaseReceiptLine;
use App\Models\Purchases\StockItem;
use App\Models\User;
use App\Support\Ledger\LedgerContext;
use Carbon\CarbonInterface;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\Registry;
use Dot\Connect\Support\Connect;

/**
 * Equipment that arrived on an order, for the asset register in Dot.Assets. Dot.Finance only says what came and offers the way there: the
 * asset is made in Dot.Assets, by the person, and approved by someone else there. Off unless FINANCE_ASSETS_LINK_ENABLED is on.
 */
class DeliveredEquipment
{
    public const PLATFORM = 'assets';

    public static function enabled(): bool
    {
        return (bool) config('purchases.assets_link.enabled') && PurchaseOrder::enabled() && StockItem::enabled() && Connect::enabled();
    }

    /**
     * One line of a company's order, or null when it is not equipment, belongs to someone else, or nothing of it is here.
     *
     * @return array<string, mixed>|null
     */
    public function find(LedgerContext $context, string $uuid): ?array
    {
        return LedgerContext::run($context, function () use ($context, $uuid) {
            $line = PurchaseOrderLine::query()->forContext($context)->where('equipment_uuid', $uuid)->where('goes_to', 'equipment')->with('order.party')->first();
            $order = $line?->order;

            if ($line === null || $order === null || $order->status === 'cancelled') {
                return null;
            }

            [$quantity, $last] = $this->arrived($line);

            if ($quantity < 1) {
                return null;
            }

            return [
                'uuid' => $line->equipment_uuid,
                'description' => $line->description,
                'delivered' => $quantity,
                'delivered_on' => $last?->toDateString(),
                'supplier' => $order->party?->name,
                'order_number' => $order->number,
                'currency' => $order->currency,
                'unit_price_cents' => $line->unit_price_cents,
                'price_includes_vat' => (bool) $order->tax_inclusive,
            ];
        });
    }

    /**
     * Where each delivered equipment line of an order opens in Dot.Assets, for this person. Empty when any side is not ready for it, so no
     * link is ever shown that InfoDot would refuse.
     *
     * @return list<array{description: string, delivered: int, url: string}>
     */
    public function links(User $user, PurchaseOrder $order): array
    {
        $context = $order->ledgerContext();
        $team = $context->isCompany() ? $context->team() : null;

        if (! self::enabled() || blank($user->infodot_user_uuid) || blank($team?->infodot_team_uuid) || $order->status === 'cancelled') {
            return [];
        }

        $lines = $order->lines->filter(fn (PurchaseOrderLine $line) => $line->goes_to === 'equipment' && $line->equipment_uuid !== null);

        if ($lines->isEmpty()) {
            return [];
        }

        try {
            $registry = app(Registry::class);

            if (! in_array('records.read', $registry->scopesFor(self::PLATFORM, (string) config('dotconnect.platform')), true)) {
                return [];
            }

            $base = $registry->url(self::PLATFORM);
        } catch (ConnectUnavailable) {
            return [];
        }

        $links = [];
        foreach ($lines as $line) {
            [$quantity] = LedgerContext::run($context, fn () => $this->arrived($line));

            if ($quantity >= 1) {
                $links[] = ['description' => $line->description, 'delivered' => $quantity, 'url' => $base.'/assets/new/from-finance/'.$line->equipment_uuid];
            }
        }

        return $links;
    }

    /** @return array{int, CarbonInterface|null} whole items here now, and the day the last of them came */
    private function arrived(PurchaseOrderLine $line): array
    {
        $rows = PurchaseReceiptLine::query()->where('purchase_order_line_id', $line->id)->whereHas('receipt', fn ($q) => $q->whereNull('undone_at'))->with('receipt')->get();
        $latest = $rows->map(fn (PurchaseReceiptLine $row) => $row->receipt)->filter()->sortByDesc(fn (PurchaseReceipt $receipt) => $receipt->received_on->toDateString())->first();

        return [intdiv((int) $rows->sum('quantity_e4'), 10_000), $latest?->received_on];
    }
}
