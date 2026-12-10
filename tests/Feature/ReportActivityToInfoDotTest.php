<?php

namespace Tests\Feature;

use App\Models\Controls\ApprovalRequest;
use App\Models\Purchases\Bill;
use App\Models\Shared\Party;
use App\Support\Ledger\LedgerContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsSales;
use Tests\TestCase;

/**
 * Digital office O4: each company linked to InfoDot gets one complete report of what waits in its books (invoices overdue, bills overdue
 * or due within a week, approvals waiting) with its figures, all for its owners and admins only, and nothing from another company.
 */
class ReportActivityToInfoDotTest extends TestCase
{
    use BuildsSales;
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private bool $hubDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'finance', 'dotconnect.hub' => self::HUB, 'dotconnect.secret' => Str::random(40)]);

        Http::fake([self::HUB.'/api/connect/v1/activity' => function (Request $request) {
            if ($this->hubDown) {
                return Http::response(null, 500);
            }
            $this->reports[] = $request->data();

            return Http::response(['saved' => count($request['items'])]);
        }]);

        $this->setUpSales();
        $this->company->forceFill(['infodot_team_uuid' => self::COMPANY])->save();
    }

    private function bill(string $number, string $due, int $cents, string $status = 'open'): Bill
    {
        return LedgerContext::run($this->ledger, function () use ($number, $due, $cents, $status) {
            $supplier = Party::create($this->ledger->ownerAttributes() + ['type' => 'supplier', 'name' => 'Supplier '.$number, 'status' => 'active']);
            $bill = new Bill;
            $bill->forceFill($this->ledger->ownerAttributes() + [
                'kind' => 'bill', 'party_id' => $supplier->id, 'number' => $number, 'supplier_reference' => 'REF-'.$number, 'supplier_reference_norm' => 'REF'.$number,
                'status' => $status, 'bill_date' => '2026-11-01', 'due_date' => $due, 'currency' => 'ZAR', 'tax_inclusive' => false,
                'subtotal_cents' => $cents, 'tax_cents' => 0, 'total_cents' => $cents, 'claimable_tax_cents' => 0, 'base_total_cents' => $cents,
                'document_type' => 'tax_invoice', 'source' => 'manual', 'created_by' => $this->owner->id,
            ])->save();

            return $bill;
        });
    }

    public function test_waiting_money_work_and_figures_go_to_owners_and_admins_only(): void
    {
        $late = $this->issued(null, ['issue_date' => '2026-11-01', 'due_date' => '2026-11-28']);
        $this->issued(null, ['issue_date' => '2026-12-01', 'due_date' => '2026-12-31']);
        $b1 = 'bill-'.$this->bill('B-1', '2026-12-05', 50_000)->id;
        $b2 = 'bill-'.$this->bill('B-2', '2026-12-10', 20_000)->id;
        $b3 = 'bill-'.$this->bill('B-3', '2026-12-14', 30_000)->id;
        $this->bill('B-4', '2027-01-20', 40_000);
        $this->bill('B-5', '2026-12-01', 10_000, 'paid');
        $approval = LedgerContext::run($this->ledger, function () use ($b3): ApprovalRequest {
            $request = new ApprovalRequest;
            $request->forceFill($this->ledger->ownerAttributes() + [
                'subject_kind' => 'bill', 'approvable_type' => Bill::class, 'approvable_id' => (int) substr($b3, 5), 'label' => 'Office chairs', 'amount_cents' => 900_000,
                'currency' => 'ZAR', 'snapshot' => [], 'requested_by' => $this->owner->id, 'requested_at' => '2026-12-08 09:00:00', 'status' => 'pending',
                'approver_capability' => 'approve-bill',
            ])->save();

            return $request;
        });
        $ap = 'approval-'.$approval->id;

        $this->artisan('finance:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports);
        $report = $this->reports[0];
        $this->assertSame(self::COMPANY, $report['company']);
        $this->assertTrue($report['complete']);

        $items = collect($report['items'])->keyBy('id');
        $this->assertEqualsCanonicalizing(['invoice-'.$late->id, $b1, $b2, $b3, $ap], $items->keys()->all(), 'Not the invoice due later, the bill due next month or the paid bill');
        $this->assertCount(5, $report['items']);
        $this->assertSame(['overdue', '2026-11-28'], [$items['invoice-'.$late->id]['kind'], $items['invoice-'.$late->id]['due']]);
        $this->assertSame('12 days overdue', $items['invoice-'.$late->id]['what']);
        $this->assertStringContainsString('to Acme Retail', $items['invoice-'.$late->id]['title']);
        $this->assertSame(['overdue', 'due_today', 'due_soon'], [$items[$b1]['kind'], $items[$b2]['kind'], $items[$b3]['kind']]);
        $this->assertSame('Bill B-1 from Supplier B-1', $items[$b1]['title']);
        $this->assertSame('approval', $items[$ap]['kind']);
        $this->assertTrue(collect($report['items'])->every(fn ($i) => $i['audience'] === 'approvers' && ! isset($i['person'])));

        $figures = collect($report['summary'])->keyBy('label');
        $this->assertSame([1, 1, 2, 1], [$figures['Invoices overdue']['count'], $figures['Bills overdue']['count'], $figures['Bills due this week']['count'], $figures['Approvals waiting']['count']]);
        $this->assertStringContainsString('500.00', $figures['Bills overdue']['amount']);
        $this->assertStringContainsString('500.00', $figures['Bills due this week']['amount']);
        $this->assertTrue(collect($report['summary'])->every(fn ($f) => $f['audience'] === 'approvers'));
    }

    public function test_a_company_with_nothing_waiting_still_reports_and_others_are_left_out(): void
    {
        $this->company->forceFill(['infodot_team_uuid' => null])->save();
        $this->artisan('finance:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports, 'A company not linked to InfoDot is not reported');

        $this->company->forceFill(['infodot_team_uuid' => self::COMPANY])->save();
        $this->artisan('finance:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports[0]['items']);
        $this->assertSame([0, 0, 0, 0], collect($this->reports[0]['summary'])->pluck('count')->all());
        $this->assertFalse(collect($this->reports[0]['summary'])->contains(fn ($f) => isset($f['amount'])), 'No amount for an empty figure');
    }

    public function test_nothing_is_sent_while_connect_is_off_and_an_unreachable_hub_does_not_fail_the_run(): void
    {
        config(['dotconnect.enabled' => false]);
        $this->artisan('finance:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports);

        config(['dotconnect.enabled' => true]);
        $this->hubDown = true;
        $this->artisan('finance:report-activity')->expectsOutputToContain('1 not reached')->assertSuccessful();
    }
}
