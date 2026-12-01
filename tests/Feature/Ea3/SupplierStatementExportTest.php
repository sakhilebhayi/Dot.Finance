<?php

namespace Tests\Feature\Ea3;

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
}
