<?php

namespace App\Services\Billing;

use App\Models\Billing\BillingPlatform;
use App\Models\Billing\BillingPrice;
use App\Models\Billing\BillingProduct;
use DomainException;

/**
 * Prices a basket from the price book (central billing 2e). A platform sends products and quantities, never an amount. Each line uses
 * the version in force now; VAT is worked out per line from whether that price includes it, in whole cents.
 */
final class BillingQuotes
{
    public function __construct(private readonly PriceBook $book) {}

    /**
     * @param  mixed  $items  list of {product, quantity}
     * @return array{interval: string, lines: list<array{product: BillingProduct, price: BillingPrice, quantity: int, unit_cents: int, line_cents: int, excl_cents: int, vat_cents: int, incl_cents: int}>, subtotal_cents: int, vat_cents: int, total_cents: int, currency: string}
     */
    public function quote(BillingPlatform $platform, mixed $items, string $interval): array
    {
        if (! in_array($interval, BillingPrice::INTERVALS, true)) {
            throw new DomainException('interval_invalid');
        }

        if (! is_array($items) || $items === [] || count($items) > 20 || ! array_is_list($items)) {
            throw new DomainException('items_invalid');
        }

        $rate = (int) config('billing.vat_percent', 15);
        $lines = [];
        $seen = [];

        foreach ($items as $item) {
            $code = is_array($item) ? ($item['product'] ?? null) : null;
            $quantity = is_array($item) ? ($item['quantity'] ?? null) : null;

            if (! is_string($code) || ! is_int($quantity) || $quantity < 1 || $quantity > 10000 || isset($seen[$code])) {
                throw new DomainException('items_invalid');
            }
            $seen[$code] = true;

            $product = BillingProduct::query()->where('code', $code)->where('billing_platform_id', $platform->id)->where('status', BillingProduct::APPROVED)->first();
            if ($product === null) {
                throw new DomainException('product_not_found');
            }

            $price = $this->book->current($product, $interval);
            if ($price === null) {
                throw new DomainException('price_not_found');
            }

            $line = $price->amount_cents * $quantity;
            if ($price->vat_inclusive) {
                $vat = intdiv($line * $rate * 2 + (100 + $rate), (100 + $rate) * 2); // round half up of line * rate / (100 + rate)
                $excl = $line - $vat;
            } else {
                $excl = $line;
                $vat = intdiv($line * $rate * 2 + 100, 200);
            }

            $lines[] = ['product' => $product, 'price' => $price, 'quantity' => $quantity, 'unit_cents' => $price->amount_cents, 'line_cents' => $line, 'excl_cents' => $excl, 'vat_cents' => $vat, 'incl_cents' => $excl + $vat];
        }

        return [
            'interval' => $interval, 'lines' => $lines, 'currency' => 'ZAR',
            'subtotal_cents' => array_sum(array_column($lines, 'excl_cents')),
            'vat_cents' => array_sum(array_column($lines, 'vat_cents')),
            'total_cents' => array_sum(array_column($lines, 'incl_cents')),
        ];
    }

    /**
     * @param  array{interval: string, lines: list<array<string, mixed>>, subtotal_cents: int, vat_cents: int, total_cents: int, currency: string}  $quote
     * @return array<string, mixed> the shape platforms see, also copied into invoices
     */
    public static function toApi(array $quote): array
    {
        return [
            'interval' => $quote['interval'], 'currency' => $quote['currency'],
            'lines' => array_map(fn (array $l) => [
                'product' => $l['product']->code, 'name' => $l['product']->name, 'quantity' => $l['quantity'], 'unit_cents' => $l['unit_cents'],
                'price_version' => $l['price']->version, 'vat_inclusive' => $l['price']->vat_inclusive,
                'excl_cents' => $l['excl_cents'], 'vat_cents' => $l['vat_cents'], 'incl_cents' => $l['incl_cents'],
            ], $quote['lines']),
            'subtotal_cents' => $quote['subtotal_cents'], 'vat_cents' => $quote['vat_cents'], 'total_cents' => $quote['total_cents'],
        ];
    }
}
