<?php

namespace Tests\Unit\Intelligence;

use App\Services\Intelligence\PeriodParser;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class PeriodParserTest extends TestCase
{
    /** A quarter before 31 December is "31 September", which rolls into October: "last quarter" answered with the current one. */
    public function test_last_quarter_is_the_quarter_before_on_every_day_of_the_year(): void
    {
        for ($day = CarbonImmutable::parse('2027-01-01 10:00'); $day->year < 2029; $day = $day->addDay()) {
            $start = CarbonImmutable::create($day->year, intdiv($day->month - 1, 3) * 3 + 1, 1);
            $period = (new PeriodParser)->parse('What did we spend last quarter?', $day);

            $this->assertSame(
                [$start->subMonths(3)->toDateString(), $start->subDay()->toDateString()],
                [$period->from->toDateString(), $period->to->toDateString()],
                $day->toDateString(),
            );
        }
    }

    /** Three months before 31 May is "31 February", which rolled into 3 March: the first days of the period were left out. */
    public function test_the_last_months_start_on_the_right_day_on_every_day_of_the_year(): void
    {
        $this->assertSame('2027-03-01', (new PeriodParser)->parse('spend over the last 3 months', CarbonImmutable::parse('2027-05-31'))->fromDate());

        for ($day = CarbonImmutable::parse('2027-01-01 10:00'); $day->year < 2029; $day = $day->addDay()) {
            foreach ([1, 3, 12] as $n) {
                $month = $day->startOfMonth()->subMonths($n);
                $period = (new PeriodParser)->parse("spend over the last {$n} months", $day);

                $this->assertSame(
                    [$month->setDay(min($day->day, $month->daysInMonth))->addDay()->toDateString(), $day->toDateString()],
                    [$period->fromDate(), $period->toDate()],
                    "last {$n} months on {$day->toDateString()}",
                );
            }
        }
    }

    /** A period of several months that starts on a 1st was compared with one month, so "this year" looked many times higher. */
    public function test_a_period_is_compared_with_one_of_the_same_length(): void
    {
        $cases = [
            ['last 3 months', '2027-05-31', '2026-11-29', '2027-02-28', 'the 92 days before'],
            ['this year', '2027-05-15', '2026-08-19', '2026-12-31', 'the 135 days before'],
            ['this quarter', '2027-05-15', '2027-02-15', '2027-03-31', 'the 45 days before'],
            ['last quarter', '2027-05-15', '2026-10-03', '2026-12-31', 'the 90 days before'],
            // Within one month: the same stretch of the month before, as always.
            ['this month', '2027-05-15', '2027-04-01', '2027-04-15', '1 to 15 April 2027'],
            ['last month', '2027-05-15', '2027-03-01', '2027-03-31', 'March 2027'],
        ];

        foreach ($cases as [$words, $today, $from, $to, $label]) {
            $before = (new PeriodParser)->parse("What did we spend {$words}?", CarbonImmutable::parse($today))->previous();
            $this->assertSame([$from, $to, $label], [$before->fromDate(), $before->toDate(), $before->label], $words);
        }
    }
}
