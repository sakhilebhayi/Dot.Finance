<?php

namespace App\Services\InfoDot;

use App\Enums\Capability;
use App\Models\Accounting\LedgerSetting;
use App\Models\Purchases\Bill;
use App\Models\Purchases\ExpenseClaim;
use App\Models\Sales\SalesDocument;
use App\Models\Tax\TaxDeadline;
use App\Models\Team;
use App\Models\User;
use App\Services\Planning\CashPosition;
use App\Services\Purchases\ApLedger;
use App\Services\Sales\ReceivablesLedger;
use App\Support\Ledger\LedgerAccess;
use App\Support\Ledger\LedgerContext;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Dot\Connect\Contracts\SummaryProvider;
use Dot\Connect\Jwt\Pass;

/**
 * GET /api/connect/v1/summary in Dot.Finance (R-81): a business's money position in totals, so Dot.Brains can say "R12,400 is
 * overdue from customers" without reading an invoice. Totals only: no customer, no supplier, no invoice, no account name. The
 * figures are the ones Finance's own pages show (the receivables and payables ledgers, the cash position), in the ledger's base
 * currency. Only for a person Finance lets view the company's finances; a platform acting as itself gets nothing, and so does
 * the personal ledger.
 */
class FinanceSummary implements SummaryProvider
{
    public function __construct(
        private readonly ReceivablesLedger $receivables,
        private readonly ApLedger $payables,
        private readonly CashPosition $cash,
    ) {}

    public function summary(string $companyUuid, Pass $pass): ?array
    {
        if (! $pass->isForPerson() || $pass->companyUuid !== $companyUuid) {
            return null;
        }

        $team = Team::where('infodot_team_uuid', $companyUuid)->where('personal_team', false)->first();
        $person = User::where('infodot_user_uuid', $pass->personUuid)->first();

        if ($team === null || $person === null) {
            return null;
        }

        $context = LedgerContext::company($team);

        if (! (LedgerAccess::for($person, $context)?->can(Capability::ViewFinance) ?? false)) {
            return null;
        }

        $settings = LedgerSetting::query()->forContext($context)->first();
        $currency = (string) ($settings->base_currency ?? 'ZAR');
        $today = CarbonImmutable::today();

        // The ageing tables Finance's Receivables and Payables pages show: open items less credits, by how late they are.
        $ar = $this->receivables->ageing($context, 'due', $today)['totals'];
        $arLate = $ar['d30'] + $ar['d60'] + $ar['d90'] + $ar['d120'] + $ar['d120p'];
        $apItems = $this->payables->openItems($context, $today);
        $ap = $this->payables->ageing($context, $today, $apItems)['totals'];
        $apLate = array_sum($ap) - $ap['current'];
        $invoicesLate = $this->receivables->openItems($context)->filter(fn (array $i) => $i['open_cents'] > 0 && $i['document']->due_date !== null && $i['document']->due_date->toDateString() < $today->toDateString())->count();
        $deadlines = TaxDeadline::query()->forContext($context)->whereNotIn('status', ['submitted', 'paid', 'waived'])->get()
            ->map(fn (TaxDeadline $d) => $d->displayStatus($today));

        return [
            'currency' => $currency,
            'cash_available' => $settings === null ? null : Money::format($this->cash->now($context, $settings)['available_cents'], $currency),
            'owed_by_customers' => Money::format((int) $ar['total'], $currency),
            'invoices_unpaid' => (int) $ar['count'],
            'invoices_overdue' => $invoicesLate,
            'owed_by_customers_overdue' => Money::format((int) $arLate, $currency),
            'owed_to_suppliers' => Money::format((int) array_sum($ap), $currency),
            'supplier_bills_and_claims_overdue' => $apItems->filter(fn (array $i) => (int) $i['open_base'] > 0 && (int) ($i['days_overdue'] ?? 0) > 0)->count(),
            'owed_to_suppliers_overdue' => Money::format((int) $apLate, $currency),
            'invoices_waiting_for_approval' => SalesDocument::query()->forContext($context)->where('status', 'awaiting_approval')->count(),
            'bills_waiting_for_approval' => Bill::query()->forContext($context)->where('status', 'awaiting_approval')->count(),
            'expense_claims_waiting_for_approval' => ExpenseClaim::query()->forContext($context)->where('status', 'awaiting_approval')->count(),
            'tax_deadlines_overdue' => $deadlines->filter(fn (string $s) => $s === 'overdue')->count(),
            'tax_deadlines_due_in_the_next_14_days' => $deadlines->filter(fn (string $s) => in_array($s, ['due', 'prepared'], true))->count(),
        ];
    }
}
