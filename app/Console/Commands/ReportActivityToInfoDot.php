<?php

namespace App\Console\Commands;

use App\Enums\ApprovalSubject;
use App\Models\Controls\ApprovalRequest;
use App\Models\Purchases\Bill;
use App\Models\Sales\SalesDocument;
use App\Models\Team;
use App\Services\Sales\ReceivablesLedger;
use App\Services\Shared\PaymentAllocator;
use App\Support\Ledger\LedgerContext;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Digital office, O4: tells InfoDot, for each company linked to it, what in its books needs attention now, so the company's office on
 * InfoDot can show it. Each report is the company's whole current set ("complete"): an invoice paid or a bill settled simply drops out on
 * the next run, and a company with nothing waiting still reports, which tells InfoDot that Dot.Finance is alive.
 *
 * Items: customer invoices past their due date and still owing; supplier bills overdue or due within a week; approvals still waiting.
 * Figures: invoices overdue and bills overdue (with what is owed, when it is all in one currency), bills due this week and approvals
 * waiting. Money is for the company's owners and admins only, so every item and every figure goes to them ("approvers"), never to
 * everyone in the company. Read one company's ledger at a time, inside LedgerContext::run(). Nothing runs while Dot Connect is off.
 */
class ReportActivityToInfoDot extends Command
{
    protected $signature = 'finance:report-activity';

    protected $description = 'Send each linked company\'s overdue invoices, bills due and waiting approvals to its InfoDot office.';

    /** InfoDot takes at most this many items in one report; the most overdue go first. */
    private const LIMIT = 100;

    /** A bill due within this many days counts as due soon. */
    private const SOON_DAYS = 7;

    public function handle(Hub $hub): int
    {
        if (! Connect::enabled()) {
            $this->info('Dot Connect is off; nothing sent.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        Team::query()->whereNotNull('infodot_team_uuid')->where('personal_team', false)->orderBy('id')
            ->each(function (Team $team) use ($hub, &$sent, &$failed) {
                try {
                    $context = LedgerContext::company($team);
                    [$items, $summary] = LedgerContext::run($context, fn () => $this->report($context));
                    $response = $hub->request()->post('/activity', [
                        'company' => $team->infodot_team_uuid,
                        'items' => $items,
                        'complete' => true,
                        'summary' => $summary,
                    ]);
                } catch (\Throwable $e) {
                    report($e);
                    $failed++;

                    return;
                }

                // 404: the company no longer holds Dot.Finance on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /** @return array{0: list<array<string, string>>, 1: list<array<string, mixed>>} */
    private function report(LedgerContext $context): array
    {
        $today = CarbonImmutable::today();
        $soon = $today->addDays(self::SOON_DAYS);

        $invoices = $this->overdueInvoices($context, $today);
        $bills = $this->billsDue($today, $soon);
        $approvals = ApprovalRequest::query()->forContext($context)->where('status', ApprovalRequest::PENDING)->orderBy('requested_at')->orderBy('id')->get();

        $overdueBills = $bills->filter(fn (array $b) => $b['due']->lt($today));
        $billsThisWeek = $bills->filter(fn (array $b) => $b['due']->gte($today));

        $items = collect()
            ->concat($invoices->map(fn (array $i) => $this->item(
                'invoice-'.$i['document']->id,
                $i['document']->title().' '.$i['document']->displayRef().$this->to($i['document']->customer_snapshot['name'] ?? null, 'to'),
                $this->overdueText($i['due'], $today),
                route('sales.documents.show', $i['document']->id), $i['due']->addDay(), 'high', 'overdue', $i['due'],
            )))
            ->concat($bills->map(function (array $b) use ($today) {
                $overdue = $b['due']->lt($today);
                $isToday = $b['due']->equalTo($today);

                return $this->item(
                    'bill-'.$b['bill']->id,
                    'Bill '.$b['bill']->displayNumber().$this->to(data_get($b['bill'], 'party.name'), 'from'),
                    $overdue ? $this->overdueText($b['due'], $today) : ($isToday ? 'Due today' : 'Due '.$b['due']->format('j M')),
                    route('purchases.bills.show', $b['bill']->id), $overdue ? $b['due']->addDay() : $today, $overdue ? 'high' : 'normal',
                    $overdue ? 'overdue' : ($isToday ? 'due_today' : 'due_soon'), $b['due'],
                );
            }))
            ->concat($approvals->map(fn (ApprovalRequest $a) => $this->item(
                'approval-'.$a->id,
                'Approve '.mb_strtolower(($kind = $a->getAttribute('subject_kind')) instanceof ApprovalSubject ? $kind->label() : 'item').($a->label ? ': '.$a->label : ''),
                'Waiting since '.CarbonImmutable::parse($a->requested_at)->format('j M'),
                route('controls.approvals.index'), CarbonImmutable::parse($a->requested_at), 'high', 'approval', null,
            )))
            ->sortBy([['priority', 'asc'], ['at', 'asc']])->take(self::LIMIT)->values()->all();

        $summary = [
            $this->figure('Invoices overdue', $invoices->all(), 'attention', route('sales.invoices.index')),
            $this->figure('Bills overdue', $overdueBills->all(), 'attention', route('purchases.bills.index')),
            $this->figure('Bills due this week', $billsThisWeek->all(), 'warning', route('purchases.bills.index')),
            ['label' => 'Approvals waiting', 'count' => $approvals->count(), 'tone' => $approvals->isNotEmpty() ? 'warning' : 'normal',
                'url' => route('controls.approvals.index'), 'audience' => 'approvers'],
        ];

        return [$items, $summary];
    }

    /**
     * Customer invoices past their due date that still owe something, with what each owes.
     *
     * @return Collection<int, array{document: SalesDocument, due: CarbonImmutable, owed: int<1, max>, currency: string}>
     */
    private function overdueInvoices(LedgerContext $context, CarbonImmutable $today): Collection
    {
        $documents = SalesDocument::query()->forContext($context)->open()->whereNotNull('sealed_at')
            ->whereNotNull('due_date')->whereDate('due_date', '<', $today->toDateString())
            ->orderBy('due_date')->orderBy('id')->limit(self::LIMIT)->get();
        $owed = app(ReceivablesLedger::class)->balances($context, $documents);

        return $documents->map(fn (SalesDocument $d) => [
            'document' => $d, 'due' => CarbonImmutable::parse($d->due_date->toDateString()), 'owed' => (int) ($owed[$d->id] ?? 0), 'currency' => (string) $d->currency,
        ])->filter(fn (array $i) => $i['owed'] > 0)->values();
    }

    /**
     * Supplier bills posted and still owing, due on or before $soon (overdue ones included), with what each owes.
     *
     * @return Collection<int, array{bill: Bill, due: CarbonImmutable, owed: int<1, max>, currency: string}>
     */
    private function billsDue(CarbonImmutable $today, CarbonImmutable $soon): Collection
    {
        $allocator = app(PaymentAllocator::class);

        return Bill::query()->where('kind', 'bill')->whereIn('status', ['open', 'partially_paid'])
            ->whereNotNull('due_date')->whereDate('due_date', '<=', $soon->toDateString())
            ->with('party:id,name')->orderBy('due_date')->orderBy('id')->limit(self::LIMIT)->get()
            ->map(fn (Bill $b) => [
                'bill' => $b, 'due' => CarbonImmutable::parse($b->due_date->toDateString()), 'owed' => $allocator->openBalance($b), 'currency' => (string) $b->currency,
            ])->filter(fn (array $b) => $b['owed'] > 0)->values();
    }

    /**
     * One figure. What is owed is added only when every entry is in the same currency: a sum across currencies would be wrong.
     *
     * @param  array<int, array{owed: int, currency: string}>  $list
     * @return array<string, mixed>
     */
    private function figure(string $label, array $list, string $tone, string $url): array
    {
        $entries = collect($list);
        $currencies = $entries->pluck('currency')->unique();

        return array_filter([
            'label' => $label,
            'count' => $entries->count(),
            'amount' => $currencies->count() === 1 ? Money::format((int) $entries->sum('owed'), (string) $currencies->first()) : null,
            'tone' => $entries->isNotEmpty() ? $tone : 'normal',
            'url' => $url,
            'audience' => 'approvers',
        ], fn ($v) => $v !== null);
    }

    /** @return array<string, string> */
    private function item(string $id, string $title, string $what, string $url, CarbonImmutable $at, string $priority, string $kind, ?CarbonImmutable $due): array
    {
        return array_filter([
            'id' => $id,
            'title' => mb_substr($title, 0, 160),
            'what' => $what,
            'kind' => $kind,
            'due' => $due?->toDateString(),
            'url' => $url,
            'at' => $at->toIso8601String(),
            'priority' => $priority,
            'audience' => 'approvers',
        ], fn ($v) => $v !== null);
    }

    private function overdueText(CarbonImmutable $due, CarbonImmutable $today): string
    {
        $days = (int) $due->diffInDays($today);

        return $days === 1 ? '1 day overdue' : $days.' days overdue';
    }

    private function to(?string $name, string $word): string
    {
        return filled($name) ? ' '.$word.' '.$name : '';
    }
}
