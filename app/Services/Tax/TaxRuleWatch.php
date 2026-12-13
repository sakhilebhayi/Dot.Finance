<?php

namespace App\Services\Tax;

use App\Models\Shared\TaxRate;
use App\Models\Shared\TaxRule;
use Carbon\CarbonImmutable;

/**
 * EA-8 (M-06): tax tables go out of date silently. This lists the rules and rates in use whose validity ends within a window, or that have
 * ended with nothing taking over, so a person who looks after tax data is told before a calculation stops, not when it does.
 *
 * "Taking over" means another usable version of the same rule (same key and qualifier) that is valid after the end date. A rule with no end
 * date is not listed. This only reads; adding next year's tables is data that a tax practitioner confirms (docs/programme/EA_TAX_DATA.md).
 */
final class TaxRuleWatch
{
    /** Days ahead of an end date that count as "about to end". */
    public const WARN_DAYS = 120;

    /**
     * @return list<array{kind: string, key: string, label: string, qualifier: string, valid_to: string, days_left: int, state: string}> soonest first
     */
    public function expiring(?CarbonImmutable $today = null, int $days = self::WARN_DAYS, string $jurisdiction = 'ZA'): array
    {
        $today ??= CarbonImmutable::today();
        $horizon = $today->addDays($days)->toDateString();
        $out = [];

        $rules = TaxRule::query()->where('jurisdiction', $jurisdiction)->whereNotNull('valid_to')->where('valid_to', '<=', $horizon)->whereIn('legal_status', TaxRule::USABLE_STATUSES)->get();
        foreach ($rules as $rule) {
            $end = CarbonImmutable::parse($rule->valid_to->toDateString());
            // A rule ended long ago and was replaced is history; only the ones still waiting for a successor, or ending soon, are shown.
            if ($end->lt($today->subYear())) {
                continue;
            }
            // A rule for one year only (its key ends in the year, like emp501.interim_2026) is complete once that year's window has closed:
            // the next year is a rule of its own, under another key, so nothing could ever "take over" from it.
            if (self::forOneYear($rule->rule_key) && $end->lt($today)) {
                continue;
            }
            $successor = TaxRule::query()->where('jurisdiction', $jurisdiction)->where('rule_key', $rule->rule_key)->where('qualifier', $rule->qualifier)
                ->whereIn('legal_status', TaxRule::USABLE_STATUSES)->where('valid_from', '>', $end->toDateString())->exists();
            if ($successor) {
                continue;
            }
            $out[] = $this->row('rule', $rule->rule_key, (string) $rule->qualifier, $end, $today);
        }

        $rates = TaxRate::query()->where('jurisdiction', $jurisdiction)->whereNotNull('valid_to')->where('valid_to', '<=', $horizon)->get();
        foreach ($rates as $rate) {
            $end = CarbonImmutable::parse($rate->valid_to->toDateString());
            if ($end->lt($today->subYear())) {
                continue;
            }
            $successor = TaxRate::query()->where('jurisdiction', $jurisdiction)->where('rate_key', $rate->rate_key)->where('valid_from', '>', $end->toDateString())->exists();
            if (! $successor) {
                $out[] = $this->row('rate', $rate->rate_key, '', $end, $today);
            }
        }

        usort($out, fn (array $a, array $b) => $a['days_left'] <=> $b['days_left']);

        return $out;
    }

    /** Whether a rule key names one year only, like "emp501.interim_2026". */
    public static function forOneYear(string $key): bool
    {
        return preg_match('/_(19|20)\d{2}$/', $key) === 1;
    }

    /** A rule key in words a person can read: "coida.min_assessment_domestic_cents" becomes "Coida min assessment domestic". */
    public static function label(string $key): string
    {
        $words = trim(preg_replace('/\s+/', ' ', str_replace(['.', '_', '-'], ' ', preg_replace('/_(cents|bp)$/', '', $key))) ?? $key);

        return ucfirst($words);
    }

    /** @return array{kind: string, key: string, label: string, qualifier: string, valid_to: string, days_left: int, state: string} */
    private function row(string $kind, string $key, string $qualifier, CarbonImmutable $end, CarbonImmutable $today): array
    {
        $left = (int) $today->diffInDays($end, false);

        return ['kind' => $kind, 'key' => $key, 'label' => self::label($key), 'qualifier' => $qualifier, 'valid_to' => $end->toDateString(), 'days_left' => $left, 'state' => $left < 0 ? 'ended, nothing takes over' : 'ends soon, nothing takes over'];
    }
}
