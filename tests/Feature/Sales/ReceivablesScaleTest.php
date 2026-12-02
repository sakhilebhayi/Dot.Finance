<?php

namespace Tests\Feature\Sales;

use App\Models\Shared\Party;
use App\Models\Shared\Payment;
use App\Services\Sales\DocumentIssuer;
use App\Services\Sales\DocumentLifecycle;
use App\Services\Sales\ReceiptService;
use App\Services\Sales\ReceivablesLedger;
use App\Support\Ledger\LedgerContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsSales;
use Tests\TestCase;

/** EA-2 (P-01): the receivables screens cost the same number of queries however many customers hold credit, and the credit list is capped. */
class ReceivablesScaleTest extends TestCase
{
    use BuildsSales;
    use RefreshDatabase;

    /** A customer of their own holding one issued credit note that nothing has applied. */
    private function customerWithCredit(string $name): Party
    {
        $customer = LedgerContext::run($this->ledger, fn () => Party::create($this->ledger->ownerAttributes() + [
            'type' => 'customer', 'name' => $name, 'legal_name' => $name.' (Pty) Ltd', 'email' => strtolower($name).'@x.test', 'status' => 'active',
            'billing_address' => ['line1' => '5 Short Road', 'city' => 'Durban', 'country' => 'South Africa'],
        ]));
        // The invoice is paid in full, so the credit note issued against it has nothing to apply to and stays a customer credit.
        $invoice = $this->issued([$this->line('Work', '1', 100_000)], [], $customer);
        LedgerContext::run($this->ledger, function () use ($invoice, $customer) {
            $receipts = app(ReceiptService::class);
            $paid = $receipts->receive($this->ledger, $this->owner, [
                'party_id' => $customer->id, 'cash_account_id' => $this->bank->id, 'amount_cents' => 115_000, 'paid_on' => now()->toDateString(), 'idempotency_key' => 'k-'.uniqid(), 'allocations' => [],
            ]);
            $payment = Payment::query()->forContext($this->ledger)->where('party_id', $customer->id)->firstOrFail();
            $receipts->allocate($this->ledger, $this->owner, $payment, $invoice, 115_000);

            $draft = app(DocumentLifecycle::class)->draftCreditNote($invoice->refresh(), $this->owner, 'Returned');
            app(DocumentIssuer::class)->issue($draft, $this->owner);
        });

        return $customer;
    }

    private function queries(callable $do): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $do();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    }

    public function test_the_credit_work_does_not_grow_with_the_number_of_customers_holding_credit(): void
    {
        $this->setUpSales();
        foreach (['Aa', 'Bb'] as $n) {
            $this->customerWithCredit($n);
        }
        $work = function () {
            $ledger = app(ReceivablesLedger::class);
            LedgerContext::run($this->ledger, function () use ($ledger) {
                $ledger->ageing($this->ledger);
                $ledger->reconcile($this->ledger);
                $ledger->summary($this->ledger);
                foreach ($ledger->unappliedCredits($this->ledger) as $credit) {
                    $credit['model']->party?->name;
                }
            });
        };
        $work(); // warm anything memoised per process
        $few = $this->queries($work);

        foreach (['Cc', 'Dd', 'Ee', 'Ff', 'Gg', 'Hh'] as $n) {
            $this->customerWithCredit($n);
        }
        $many = $this->queries($work);

        $this->assertSame($few, $many, 'queries must not grow with the number of customers holding credit');
    }

    public function test_the_receivables_page_costs_the_same_with_more_credit_and_caps_its_list(): void
    {
        $this->setUpSales();
        config(['sales.receivables_credit_list_cap' => 3]);
        foreach (['Aa', 'Bb', 'Cc'] as $n) {
            $this->customerWithCredit($n);
        }
        $this->inCompany($this->owner, $this->company)->get(route('sales.receivables.index'))->assertOk()->assertDontSee('Showing the oldest');
        $few = $this->queries(fn () => $this->inCompany($this->owner, $this->company)->get(route('sales.receivables.index'))->assertOk());

        foreach (['Dd', 'Ee', 'Ff', 'Gg', 'Hh'] as $n) {
            $this->customerWithCredit($n);
        }
        $page = null;
        $many = $this->queries(function () use (&$page) {
            $page = $this->inCompany($this->owner, $this->company)->get(route('sales.receivables.index'))->assertOk();
        });

        $this->assertSame($few, $many);
        $page->assertSee('Showing the oldest 3 of 8 credits');
        $page->assertViewHas('credits', fn ($credits) => $credits->count() === 3);
        $page->assertViewHas('creditCount', 8);
    }
}
