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
}
