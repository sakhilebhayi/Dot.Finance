<?php

namespace Tests\Feature\Tax;

use App\Models\Shared\TaxRule;
use App\Models\Tax\TaxDeadline;
use App\Services\Tax\DeadlineGenerator;
use App\Services\Tax\TaxRuleWatch;
use App\Support\Ledger\LedgerContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTaxFixtures;
use Tests\TestCase;

/** EA-8 (M-06): the ITR12 season is data, and tax tables that end with nothing taking over are said out loud. */
class Ea8TaxDataTest extends TestCase
{
    use BuildsTaxFixtures;
    use RefreshDatabase;

    private function seasonRule(string $qualifier, string $yearEnd, string $nonProvisional, string $provisional, string $from = '2020-01-01', ?string $to = null): TaxRule
    {
        return TaxRule::create([
            'jurisdiction' => 'ZA', 'tax_type' => 'INCOME_TAX', 'rule_key' => 'itr12.filing_season', 'qualifier' => $qualifier, 'value_type' => 'json',
            'value' => ['tax_year_end' => $yearEnd, 'non_provisional_due' => $nonProvisional, 'provisional_and_trusts_due' => $provisional],
            'valid_from' => $from, 'valid_to' => $to, 'legal_status' => 'enacted', 'source_url' => 'https://www.sars.gov.za/', 'source_ref' => 'test',
            'accessed_at' => '2026-12-01', 'confidence' => 'medium', 'note' => 'test season',
        ]);
    }

    public function test_a_filing_season_loaded_as_data_is_picked_up_without_a_code_change(): void
    {
        $this->taxLedger();
        $this->travelTo(CarbonImmutable::parse('2026-11-09 09:00'));
        $profile = $this->vatProfile(['legal_entity' => 'sole_proprietor', 'vat_registered' => false, 'employs_staff' => false, 'provisional_taxpayer' => false]);

        LedgerContext::run($this->tax, fn () => app(DeadlineGenerator::class)->generate($this->tax, $profile, CarbonImmutable::today()));
        $before = TaxDeadline::query()->forContext($this->tax)->where('obligation', 'itr12')->count();

        $this->seasonRule('2027', '2027-02-28', '2027-10-22', '2028-01-21');
        LedgerContext::run($this->tax, fn () => app(DeadlineGenerator::class)->generate($this->tax, $profile, CarbonImmutable::today()));

        $this->assertSame($before + 1, TaxDeadline::query()->forContext($this->tax)->where('obligation', 'itr12')->count(), 'the 2027 season appears from the data alone');
        $this->assertTrue(TaxDeadline::query()->forContext($this->tax)->where('obligation', 'itr12')->whereDate('due_date', '2027-10-22')->exists());
    }

    public function test_the_code_no_longer_names_a_filing_season_year(): void
    {
        $source = file_get_contents(app_path('Services/Tax/DeadlineGenerator.php'));

        $this->assertStringNotContainsString("'itr12.filing_season', \$asOf, '2026'", $source);
        $this->assertStringNotContainsString('this is the 2026 season', $source);
    }

    public function test_rules_ending_soon_with_nothing_taking_over_are_listed_and_the_rest_are_not(): void
    {
        $today = CarbonImmutable::parse('2026-12-02');
        $this->seasonRule('A', '2027-02-28', '2027-10-22', '2028-01-21', '2020-01-01', '2027-02-28');
        $this->seasonRule('B', '2027-02-28', '2027-10-22', '2028-01-21', '2020-01-01', '2027-02-28');
        $this->seasonRule('B', '2028-02-29', '2028-10-22', '2029-01-21', '2027-03-01', null);
        $this->seasonRule('C', '2030-02-28', '2030-10-22', '2031-01-21', '2020-01-01', '2030-02-28');

        $keys = array_map(fn (array $r) => $r['qualifier'], app(TaxRuleWatch::class)->expiring($today, 120));

        $this->assertContains('A', $keys);
        $this->assertNotContains('B', $keys, 'a successor starts after it');
        $this->assertNotContains('C', $keys, 'ends outside the window');
    }

    private function oneYearWindow(string $key, string $to): TaxRule
    {
        return TaxRule::create([
            'jurisdiction' => 'ZA', 'tax_type' => 'EMP501', 'rule_key' => $key, 'qualifier' => '', 'value_type' => 'json',
            'value' => ['window_end' => $to], 'valid_from' => '2026-03-01', 'valid_to' => $to, 'legal_status' => 'enacted',
            'source_url' => 'https://www.sars.gov.za/', 'source_ref' => 'test', 'accessed_at' => '2026-12-01', 'confidence' => 'high', 'note' => 'test window',
        ]);
    }

    public function test_a_closed_window_for_one_year_is_not_listed_but_one_still_open_is(): void
    {
        $today = CarbonImmutable::parse('2026-12-11');
        $this->oneYearWindow('emp501.interim_2026', '2026-10-31');
        $this->oneYearWindow('emp501.interim_2027', '2027-01-31');
        $this->seasonRule('A', '2027-02-28', '2027-10-22', '2028-01-21', '2020-01-01', '2026-11-30');

        $keys = array_map(fn (array $r) => $r['key'], app(TaxRuleWatch::class)->expiring($today, 120));

        $this->assertNotContains('emp501.interim_2026', $keys, 'its window has closed and the next year is a rule of its own');
        $this->assertContains('emp501.interim_2027', $keys, 'still open, so its end is still worth saying');
        $this->assertContains('itr12.filing_season', $keys, 'an ended table with no successor is still listed');
        $this->assertTrue(TaxRuleWatch::forOneYear('emp501.interim_2026'));
        $this->assertFalse(TaxRuleWatch::forOneYear('paye.medical_credit.first_dependant_cents'));
    }

    public function test_the_watch_command_fails_when_something_is_ending_and_passes_when_not(): void
    {
        $this->artisan('finance:tax:rules-watch', ['--days' => 1])->assertExitCode(0);
        $this->seasonRule('Z', '2026-12-05', '2026-12-05', '2026-12-05', '2020-01-01', now()->addDays(10)->toDateString());

        $this->artisan('finance:tax:rules-watch', ['--days' => 30])->assertExitCode(1);
    }
}
