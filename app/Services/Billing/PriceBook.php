<?php

namespace App\Services\Billing;

use App\Models\Billing\BillingPlatform;
use App\Models\Billing\BillingPrice;
use App\Models\Billing\BillingProduct;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Central billing 2c: products are defined by platforms, prices by Finance. A price version is proposed, then approved by a named
 * person; approval ends the version it replaces at the moment the new one starts. Nothing changes a price that is in force, and no
 * platform can set one. Errors are DomainExceptions whose message is a stable code.
 */
final class PriceBook
{
    public function __construct(private readonly BillingAudit $audit) {}

    public function register(BillingPlatform $platform, string $code, string $name, string $kind, string $unit): BillingProduct
    {
        if (preg_match('/^'.preg_quote($platform->code, '/').'\.[a-z0-9][a-z0-9_.-]{0,70}$/', $code) !== 1) {
            throw new DomainException('product_code_invalid');
        }

        if (! in_array($kind, BillingProduct::KINDS, true)) {
            throw new DomainException('product_kind_invalid');
        }

        $name = trim($name);
        $unit = trim($unit);
        if ($name === '' || mb_strlen($name) > 120 || $unit === '' || mb_strlen($unit) > 40) {
            throw new DomainException('product_fields_invalid');
        }

        $product = BillingProduct::query()->where('code', $code)->first();

        if ($product === null) {
            try {
                // Each insert that may clash runs in its own savepoint: on Postgres a duplicate key would otherwise abort the caller's transaction.
                $product = DB::transaction(fn () => BillingProduct::query()->create(['billing_platform_id' => $platform->id, 'code' => $code, 'name' => $name, 'kind' => $kind, 'unit' => $unit, 'status' => BillingProduct::PENDING]));
                $this->audit->record('product.registered', 'product', $code, 'platform:'.$platform->code, ['kind' => $kind]);

                return $product;
            } catch (UniqueConstraintViolationException) {
                $product = BillingProduct::query()->where('code', $code)->firstOrFail();
            }
        }

        if ($product->billing_platform_id !== $platform->id) {
            throw new DomainException('product_code_invalid');
        }

        if ($product->status === BillingProduct::RETIRED) {
            throw new DomainException('product_retired');
        }

        if ($product->status === BillingProduct::APPROVED && $product->kind !== $kind) {
            throw new DomainException('product_kind_locked');
        }

        $product->fill(['name' => $name, 'unit' => $unit, 'kind' => $kind])->save();

        return $product;
    }

    /** A Finance person approves a registered product, so it can be priced and sold. */
    public function approveProduct(BillingProduct $product, string $actor): BillingProduct
    {
        if ($product->status !== BillingProduct::PENDING) {
            throw new DomainException('product_not_pending');
        }

        $product->forceFill(['status' => BillingProduct::APPROVED])->save();
        $this->audit->record('product.approved', 'product', $product->code, $actor, []);

        return $product;
    }

    /** Retired products are no longer sold; subscriptions already running keep their lines. */
    public function retireProduct(BillingProduct $product, string $actor): BillingProduct
    {
        if ($product->status === BillingProduct::RETIRED) {
            throw new DomainException('product_retired');
        }

        $product->forceFill(['status' => BillingProduct::RETIRED])->save();
        $this->audit->record('product.retired', 'product', $product->code, $actor, []);

        return $product;
    }

    public function propose(BillingProduct $product, string $interval, int $amountCents, bool $vatInclusive, string $proposedBy, ?CarbonImmutable $validFrom = null, ?string $note = null, ?string $actor = null): BillingPrice
    {
        if ($product->status === BillingProduct::RETIRED) {
            throw new DomainException('product_retired');
        }

        if (! in_array($interval, BillingPrice::INTERVALS, true)) {
            throw new DomainException('interval_invalid');
        }

        if ($amountCents < 1 || trim($proposedBy) === '') {
            throw new DomainException('price_fields_invalid');
        }

        for ($attempt = 0; ; $attempt++) {
            $version = (int) BillingPrice::query()->where('billing_product_id', $product->id)->where('interval', $interval)->max('version') + 1;

            try {
                $price = DB::transaction(fn () => BillingPrice::query()->create([
                    'billing_product_id' => $product->id, 'interval' => $interval, 'version' => $version, 'amount_cents' => $amountCents,
                    'currency' => 'ZAR', 'vat_inclusive' => $vatInclusive, 'valid_from' => $validFrom, 'status' => 'proposed',
                    'proposed_by' => mb_substr(trim($proposedBy), 0, 120), 'note' => $note === null ? null : mb_substr($note, 0, 255),
                ]));
                $this->audit->record('price.proposed', 'product', $product->code, $actor ?? 'console:'.mb_substr(trim($proposedBy), 0, 100), [
                    'interval' => $interval, 'version' => $version, 'amount_cents' => $amountCents, 'vat_inclusive' => $vatInclusive,
                ]);

                return $price;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 2) {
                    throw $e;
                }
            }
        }
    }

    public function approve(BillingPrice $price, string $approvedBy, ?string $actor = null): BillingPrice
    {
        if (trim($approvedBy) === '') {
            throw new DomainException('approver_required');
        }

        return DB::transaction(function () use ($price, $approvedBy, $actor) {
            BillingProduct::query()->whereKey($price->billing_product_id)->lockForUpdate()->first(); // one version of a product's price is approved at a time
            $price = BillingPrice::query()->with('product')->lockForUpdate()->findOrFail($price->id);

            if ($price->status !== 'proposed') {
                throw new DomainException('price_not_proposed');
            }

            if ($price->product->status !== BillingProduct::APPROVED) {
                throw new DomainException('product_not_approved');
            }

            $starts = $price->valid_from !== null && $price->valid_from->isFuture() ? CarbonImmutable::instance($price->valid_from) : CarbonImmutable::now();
            $siblings = BillingPrice::query()->where('billing_product_id', $price->billing_product_id)->where('interval', $price->interval)->where('status', 'approved');

            // One open-ended line of versions: a new version may not start before one that is already scheduled. One starting at the
            // same moment replaces it (the old version's window closes empty and current() takes the higher version).
            if ((clone $siblings)->where('valid_from', '>', $starts)->exists()) {
                throw new DomainException('price_overlaps_scheduled_version');
            }

            (clone $siblings)->whereNull('valid_to')->update(['valid_to' => $starts]);
            $price->forceFill(['status' => 'approved', 'approved_by' => mb_substr(trim($approvedBy), 0, 120), 'approved_at' => now(), 'valid_from' => $starts])->save();
            $this->audit->record('price.approved', 'product', $price->product->code, $actor ?? 'console:'.mb_substr(trim($approvedBy), 0, 100), [
                'interval' => $price->interval, 'version' => $price->version, 'amount_cents' => $price->amount_cents, 'valid_from' => $starts->utc()->toIso8601String(),
            ]);

            return $price;
        });
    }

    public function reject(BillingPrice $price, string $by, ?string $actor = null): BillingPrice
    {
        if ($price->status !== 'proposed') {
            throw new DomainException('price_not_proposed');
        }

        // Claimed by a conditional update, so a proposal approved and rejected at the same moment ends one way only.
        $claimed = BillingPrice::query()->whereKey($price->id)->where('status', 'proposed')->update(['status' => 'rejected', 'approved_by' => mb_substr(trim($by), 0, 120), 'approved_at' => now()]);
        if ($claimed !== 1) {
            throw new DomainException('price_not_proposed');
        }
        $price->refresh();
        $this->audit->record('price.rejected', 'product', $price->product->code, $actor ?? 'console:'.mb_substr(trim($by), 0, 100), ['interval' => $price->interval, 'version' => $price->version]);

        return $price;
    }

    /** The version in force for a product and interval at a moment, or null when it has none. */
    public function current(BillingProduct $product, string $interval, ?CarbonImmutable $at = null): ?BillingPrice
    {
        $at ??= CarbonImmutable::now();

        return BillingPrice::query()->with('product')->where('billing_product_id', $product->id)->where('interval', $interval)->where('status', 'approved')
            ->where('valid_from', '<=', $at)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>', $at))
            ->orderByDesc('version')->first();
    }

    /** Parses a rand amount such as "1500", "1 500.00" or "1500,5" into cents, without floating point. */
    public static function cents(string $rand): int
    {
        $clean = str_replace([' ', "\u{00A0}"], '', trim($rand));

        if (preg_match('/^(\d{1,9})(?:[.,](\d{1,2}))?$/', $clean, $m) !== 1) {
            throw new DomainException('amount_invalid');
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }
}
