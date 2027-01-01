<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Support\Ledger\LedgerContext;
use App\Support\Money;
use Carbon\Carbon;

/**
 * How long liquid reserves would last at the recent burn rate, worked out
 * separately for each currency: ZAR reserves are never offset by USD spending.
 *
 * Reserves are the derived ledger balance of checking, savings and cash
 * accounts. The burn rate is net expense over the trailing months, from
 * income and expense transactions only (transfers are neither). This is a
 * plain arithmetic summary of the user's own ledger, not a forecast model.
 */
class ReserveRunwayCalculator
{
    private const LIQUID_ACCOUNT_TYPES = ['checking', 'savings', 'cash'];

    private const TRAILING_MONTHS = 3;

    /**
     * One result per currency the ledger holds an account in, keyed by code.
     *
     * @return array<string, array<string, mixed>>
     */
    public function calculateAll(LedgerContext $context): array
    {
        $currencies = Account::query()->forContext($context)->distinct()->orderBy('currency')->pluck('currency');

        $results = [];
        foreach ($currencies as $currency) {
            $results[$currency] = $this->calculate($context, $currency);
        }

        return $results;
    }

    /**
     * @return array<string, mixed>
     */
    public function calculate(LedgerContext $context, string $currency): array
    {
        $liquidReserves = (int) app(AccountBalances::class)->forContext($context)
            ->filter(fn (Account $a) => $a->currency === $currency && in_array($a->type, self::LIQUID_ACCOUNT_TYPES, true))
            ->sum(fn (Account $a) => $a->balanceCents());

        // The current calendar month plus the two before it: three calendar months, so the
        // divisor below (distinct months present, at most three) matches the span summed.
        // (It used subMonths(3), which spans four calendar months and overstated the burn by a third.)
        // First of the month before stepping back: from 31 January, two months back is "31 November", which rolls into December.
        $windowStart = now()->startOfMonth()->subMonths(self::TRAILING_MONTHS - 1);

        $rows = Transaction::query()->forContext($context)->counted()
            ->where('currency', $currency)
            ->whereIn('type', ['income', 'expense'])
            ->where('date', '>=', $windowStart->toDateString())
            ->selectRaw('type, date, SUM(amount_cents) AS total')
            ->groupBy('type', 'date')
            ->get();

        if ($rows->isEmpty()) {
            return [
                'available' => false,
                'reason' => 'insufficient_data',
                'currency' => $currency,
                'liquid_reserves_cents' => null,
                'avg_monthly_burn_cents' => null,
                'months' => null,
                'no_reserves' => false,
                'is_growing' => null,
                'basis' => null,
                'what_if' => null,
            ];
        }

        // Count distinct calendar months actually present in the data (not a
        // date-diff): a fractional month count would silently corrupt the average.
        $monthsSpanned = $rows->map(fn ($r) => substr((string) $r->getRawOriginal('date'), 0, 7))->unique()->count();
        $monthsSpanned = min(max(1, $monthsSpanned), self::TRAILING_MONTHS);

        $totalExpense = (int) $rows->where('type', 'expense')->sum('total');
        $totalIncome = (int) $rows->where('type', 'income')->sum('total');
        $avgMonthlyBurn = Money::divideRound($totalExpense - $totalIncome, $monthsSpanned);

        $isGrowing = $avgMonthlyBurn <= 0;
        $months = $isGrowing ? null : max(0, Money::divideRound($liquidReserves, $avgMonthlyBurn));

        $basis = sprintf(
            'Liquid %s reserves (checking + savings + cash accounts only, from the ledger) divided by average monthly net spend over the trailing %s of transaction history, as of %s.',
            $currency,
            $monthsSpanned === 1 ? '1 month' : $monthsSpanned.' months',
            now()->toDateString()
        );

        return [
            'available' => true,
            'reason' => null,
            'currency' => $currency,
            'liquid_reserves_cents' => $liquidReserves,
            'avg_monthly_burn_cents' => $avgMonthlyBurn,
            'months' => $months,
            // Reserves that are zero or below are not a runway: "0 months" would read as a measurement when it is not one.
            'no_reserves' => ! $isGrowing && $liquidReserves <= 0,
            'is_growing' => $isGrowing,
            'basis' => $basis,
            'what_if' => $this->computeWhatIf($context, $currency, $windowStart, $avgMonthlyBurn, $liquidReserves, $monthsSpanned),
        ];
    }

    private function computeWhatIf(LedgerContext $context, string $currency, Carbon $windowStart, int $avgMonthlyBurn, int $liquidReserves, int $monthsSpanned): ?array
    {
        $topCategory = Transaction::query()->forContext($context)->counted()
            ->where('currency', $currency)
            ->where('type', 'expense')
            ->where('date', '>=', $windowStart->toDateString())
            ->whereNotNull('category_id')
            ->selectRaw('category_id, SUM(amount_cents) AS total')
            ->groupBy('category_id')
            ->orderByDesc('total')
            ->first();

        if (! $topCategory) {
            return null;
        }

        $category = Category::query()->forContext($context)->withTrashed()->find($topCategory->category_id);
        if (! $category) {
            return null;
        }

        $categoryMonthlyAvg = Money::divideRound((int) $topCategory->total, $monthsSpanned);
        $adjustedBurn = $avgMonthlyBurn - $categoryMonthlyAvg;

        if ($adjustedBurn <= 0) {
            // Removing this category would eliminate the burn entirely --
            // not an informative "months without X" figure to show.
            return null;
        }

        return [
            'category' => $category->name,
            'months_without_category' => max(0, Money::divideRound($liquidReserves, $adjustedBurn)),
        ];
    }
}
