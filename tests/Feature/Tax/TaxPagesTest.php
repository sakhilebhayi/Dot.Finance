<?php

namespace Tests\Feature\Tax;

use App\Models\Shared\TaxRule;
use App\Models\Tax\TaxDeadline;
use App\Models\Tax\TaxDocument;
use App\Models\Tax\TaxPayrollRun;
use App\Models\Tax\TaxReturn;
use App\Services\Tax\DeadlineGenerator;
use App\Services\Tax\TaxReturnService;
use App\Services\Tax\TaxRuleWatch;
use App\Support\Ledger\LedgerContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTaxFixtures;
use Tests\TestCase;

class TaxPagesTest extends TestCase
{
    use BuildsTaxFixtures;
    use RefreshDatabase;

    private TaxReturn $vat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->taxLedger();
        $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00'));
        $profile = $this->vatProfile();
        $this->sale('2026-09-10', 100_000);
        $this->purchase('2026-09-15', 40_000);
        LedgerContext::run($this->tax, fn () => app(DeadlineGenerator::class)->generate($this->tax, $profile, CarbonImmutable::today()));
        $this->vat = LedgerContext::run($this->tax, fn () => app(TaxReturnService::class)->start($this->tax, 'vat201', CarbonImmutable::parse('2026-09-01'), CarbonImmutable::parse('2026-10-31'), 'Sep 2026 to Oct 2026 (category B)', $profile));
    }

    public function test_every_tax_page_opens_for_the_owner(): void
    {
        $run = TaxPayrollRun::query()->create($this->tax->ownerAttributes() + ['period_month' => '2026-10-01', 'source' => 'manual', 'status' => 'draft', 'gross_pay_cents' => 3_000_000, 'paye_cents' => 400_000, 'uif_employee_cents' => 30_000, 'uif_employer_cents' => 30_000, 'sdl_cents' => 30_000, 'employee_count' => 3]);
        $deadline = TaxDeadline::query()->forContext($this->tax)->first();
        $this->assertNotNull($deadline);

        $owner = $this->people['owner'];
        $this->withoutExceptionHandling();
        foreach ([
            route('tax.index'), route('tax.profile.edit'), route('tax.obligations'), route('tax.calendar.index'), route('tax.calendar.show', $deadline),
            route('tax.vat.index'), route('tax.vat.review'), route('tax.returns.show', $this->vat), route('tax.returns.workpaper', $this->vat), route('tax.returns.csv', $this->vat),
            route('tax.emp201.index'), route('tax.payroll.index'), route('tax.payroll.show', $run), route('tax.income.index'), route('tax.income.workpaper'), route('tax.income.csv'),
            route('tax.provisional.index'), route('tax.documents.index'), route('tax.explain.index'), route('tax.pack.index'),
        ] as $url) {
            $response = $this->inCompany($owner, $this->acme)->get($url);
            $this->assertSame(200, $response->getStatusCode(), "{$url} answered {$response->getStatusCode()}");
        }
    }

    /** A month before 31 March is "31 February", which rolls into March: the screens opened on the month that had not ended. */
    public function test_payroll_and_the_vat_review_open_on_the_month_before_on_the_last_days_of_a_month(): void
    {
        foreach ([
            '2027-03-31' => ['2027-02-01', '2027-01-01', '2027-02-28'],
            '2027-03-29' => ['2027-02-01', '2027-01-01', '2027-02-28'],
            '2027-05-31' => ['2027-04-01', '2027-03-01', '2027-04-30'],
            '2027-03-15' => ['2027-02-01', '2027-01-01', '2027-02-28'],
        ] as $today => [$month, $from, $to]) {
            $this->travelTo(CarbonImmutable::parse($today.' 10:00'));

            $this->inCompany($this->people['owner'], $this->acme)->get(route('tax.payroll.index'))->assertOk()
                ->assertViewHas('month', fn ($shown) => $shown->toDateString() === $month);
            $this->inCompany($this->people['owner'], $this->acme)->get(route('tax.vat.review'))->assertOk()
                ->assertViewHas('from', fn ($shown) => $shown->toDateString() === $from)
                ->assertViewHas('to', fn ($shown) => $shown->toDateString() === $to);
        }
    }

    public function test_the_provisional_page_says_how_the_basic_amount_grows_and_that_the_person_adds_it(): void
    {
        $this->inCompany($this->people['owner'], $this->acme)->get(route('tax.provisional.index'))->assertOk()
            ->assertSee('add 8 percent of the basic amount for each year up to the end of the year you are estimating, without compounding')
            ->assertSee('enter the basic amount with it already added')
            ->assertDontSee('not settled');
    }

    public function test_the_ending_tables_say_when_next_years_figures_come_and_how_many_more_there_are(): void
    {
        foreach (range(1, 8) as $n) {
            TaxRule::create([
                'jurisdiction' => 'ZA', 'tax_type' => 'PAYE', 'rule_key' => 'paye.test_figure_'.$n.'_cents', 'qualifier' => '', 'value_type' => 'money_cents',
                'value' => 100, 'valid_from' => '2026-03-01', 'valid_to' => '2027-02-28', 'legal_status' => 'enacted',
                'source_url' => 'https://www.sars.gov.za/', 'source_ref' => 'test', 'accessed_at' => '2026-12-01', 'confidence' => 'high', 'note' => 'test',
            ]);
        }

        $listed = count(app(TaxRuleWatch::class)->expiring(CarbonImmutable::today()));
        $this->assertGreaterThan(6, $listed);

        $page = $this->inCompany($this->people['owner'], $this->acme)->get(route('tax.index'))->assertOk();
        $page->assertSee('Some tax tables end soon')->assertSee('published from late February, with the Budget')->assertSee('And '.($listed - 6).' more.')
            ->assertDontSee('Emp501 interim 2026');
    }

    public function test_the_documents_tab_opens_when_the_vault_holds_records(): void
    {
        // EA-4, U-01: the page called a method the model did not have, so it answered 500 as soon as one record existed.
        $owner = $this->people['owner'];
        TaxDocument::query()->create($this->tax->ownerAttributes() + ['category' => 'vat_return_proof', 'title' => 'VAT201 acknowledgement', 'period_label' => 'Sep 2026 to Oct 2026', 'document_date' => '2026-11-05', 'retention_until' => '2031-11-09', 'retention_basis' => 'Tax Administration Act, section 29']);
        TaxDocument::query()->create($this->tax->ownerAttributes() + ['category' => 'other', 'title' => 'A letter with no period', 'retention_until' => '2031-11-09', 'retention_basis' => 'x']);

        $page = $this->inCompany($owner, $this->acme)->get(route('tax.documents.index'))->assertOk();
        $page->assertSee('VAT201 acknowledgement')->assertSee('Sep 2026 to Oct 2026')->assertSee('A letter with no period')->assertSee('9 Nov 2031');
    }

    public function test_the_tax_pages_use_plain_labels_and_keep_internal_words_behind_show_working(): void
    {
        $owner = $this->people['owner'];

        $overview = $this->inCompany($owner, $this->acme)->get(route('tax.index'))->assertOk();
        $overview->assertSee('VAT return (VAT201)')->assertSee('Applies to you')->assertDontSee('category B')->assertDontSee('reminder record(s)');
        $this->assertStringNotContainsString('str_replace', $overview->getContent());

        $return = $this->inCompany($owner, $this->acme)->get(route('tax.returns.show', $this->vat))->assertOk();
        $return->assertSee('Sep 2026 to Oct 2026 (two-month period)')->assertDontSee('(category B)')->assertSee('Output tax (VAT you charged)')->assertSee('Input tax (VAT you paid)');

        // Every amount in the box table and the totals carries one of the four basis tags.
        $html = $return->getContent();
        $this->assertGreaterThanOrEqual(substr_count($html, 'class="tax-box"'), substr_count($html, 'Calculated') + substr_count($html, 'You entered'), 'each field shows how its amount came to be');

        $obligations = $this->inCompany($owner, $this->acme)->get(route('tax.obligations'))->assertOk();
        $obligations->assertSee('Show working');
        // Internal identifiers may appear, but only inside a "Show working" disclosure.
        $outside = preg_replace('#<details.*?</details>#s', '', $obligations->getContent());
        $this->assertDoesNotMatchRegularExpression('/tax_rules#\d+|tax_rates#\d+|ZA_VAT_STD/', $outside);
    }

    public function test_the_working_paper_is_a_standalone_light_page_with_print_rules(): void
    {
        $paper = $this->inCompany($this->people['owner'], $this->acme)->get(route('tax.returns.workpaper', $this->vat))->assertOk();
        $html = $paper->getContent();

        $this->assertStringContainsString('class="tax-print"', $html);
        $this->assertStringContainsString('data-theme="light"', $html);
        $this->assertSame(1, substr_count($html, '<h1>'), 'one title');
        $this->assertStringContainsString('PREPARED, NOT SUBMITTED', $html, 'the banner a printed copy must carry');
        $this->assertStringContainsString('<caption>', $html);
        $this->assertStringNotContainsString('fx-side', $html, 'no app chrome on the paper');
    }
}
