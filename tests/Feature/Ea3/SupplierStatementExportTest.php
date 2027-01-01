<?php

namespace Tests\Feature\Ea3;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsPurchases;
use Tests\TestCase;

/** EA-3 (S-06): taking a supplier statement away as a CSV is an export, the same capability every other export needs. */
class SupplierStatementExportTest extends TestCase
{
    use BuildsPurchases;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchases();
    }

    public function test_a_viewer_reads_the_statement_but_cannot_download_it(): void
    {
        $viewer = $this->member('viewer');

        $this->inCompany($viewer, $this->company)->get(route('purchases.suppliers.statement', $this->supplier))->assertOk();
        $this->get(route('purchases.suppliers.statement', [$this->supplier, 'format' => 'csv']))->assertForbidden();
    }

    public function test_someone_who_may_export_reports_can(): void
    {
        $bookkeeper = $this->member('bookkeeper');

        $this->inCompany($bookkeeper, $this->company)->get(route('purchases.suppliers.statement', [$this->supplier, 'format' => 'csv']))->assertOk();
    }

    /** Three months before 31 May is "31 February", which rolled into 3 March: the first days of the period were left out. */
    public function test_a_statement_with_no_dates_starts_three_months_back_on_every_day_of_the_month(): void
    {
        foreach (['2027-05-31' => '2027-02-28', '2027-05-29' => '2027-02-28', '2028-05-31' => '2028-02-29', '2027-07-31' => '2027-04-30', '2027-05-15' => '2027-02-15'] as $today => $from) {
            $this->travelTo(CarbonImmutable::parse($today.' 10:00'));
            $this->inCompany($this->owner, $this->company)->get(route('purchases.suppliers.statement', $this->supplier))->assertOk()
                ->assertViewHas('from', fn ($shown) => $shown->toDateString() === $from)
                ->assertViewHas('to', fn ($shown) => $shown->toDateString() === $today);
        }
    }
}
