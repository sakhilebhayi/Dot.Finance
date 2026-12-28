<?php

namespace App\Services\Purchases;

use App\Enums\Capability;
use App\Jobs\SendPurchaseOrder;
use App\Models\Controls\ApprovalRequest;
use App\Models\Purchases\BillLine;
use App\Models\Purchases\PurchaseOrder;
use App\Models\Purchases\PurchaseOrderLine;
use App\Models\Shared\Currency;
use App\Models\Shared\Party;
use App\Models\User;
use App\Services\Controls\ApprovalService;
use App\Services\Shared\Numbering;
use App\Support\Ledger\LedgerAccess;
use App\Support\Ledger\LedgerContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The life of a purchase: draft -> (approval) -> approved -> ordered -> closed, or cancelled. Every state change is one transaction, locks
 * the row and re-reads it. Nothing here posts to the ledger.
 *
 *   saveDraft   create or replace a request; the server works out every amount
 *   submit      ask for approval when the business's rule covers the amount, or when the person asking may not enter bills themselves
 *   withdraw    take a request that is still waiting back to draft
 *   place       an approved request becomes a numbered order to one supplier; from here nothing about it is edited
 *   send        email the order to the supplier, off the request
 *   close       the order is finished with, with a reason
 *   cancel      an approved request or an order that will not go ahead, with a reason
 *
 * What was approved is what is ordered: an approved request cannot be edited (copy it to a new one instead), so an approval can never be
 * carried over to different goods or a different supplier at the same price.
 *
 * Who may call each is the policy's job (PurchaseOrderPolicy).
 */
final class PurchaseOrderWorkflow
{
    /** The largest amount one line may come to, in cents. Times the four decimals of a quantity it still fits a 64-bit integer. */
    private const LINE_CEILING_CENTS = 100_000_000_000_000;

    public function __construct(
        private readonly PurchaseLedger $ledger,
        private readonly ApprovalService $approvals,
        private readonly Numbering $numbering,
        private readonly PurchaseOrderRenderer $renderer,
    ) {}

    /**
     * @param  array<string, mixed>  $data  title, reason, needed_by, party_id, currency, fx_rate_e8, tax_inclusive, client_token, expected_version,
     *                                      lines[] of description, quantity, unit_price_cents
     *
     * @throws PurchasesException
     */
    public function saveDraft(LedgerContext $context, User $by, array $data, ?PurchaseOrder $order = null): PurchaseOrder
    {
        return LedgerContext::run($context, function () use ($context, $by, $data, $order) {
            $token = $order === null ? ($data['client_token'] ?? null) : null;
            if ($token && ($existing = PurchaseOrder::query()->where('client_token', $token)->first())) {
                return $existing; // the form was submitted twice: the first one stands
            }

            $supplier = empty($data['party_id']) ? null : $this->supplier((int) $data['party_id']);
            $base = $this->ledger->baseCurrencyOrDefault($context);
            $currency = strtoupper((string) (($data['currency'] ?? null) ?: $base));
            if (! Currency::query()->where('code', $currency)->exists()) {
                throw new PurchasesException("{$currency} is not a currency this app knows.", 'bad_currency');
            }
            $rate = $this->ledger->rateFor($context, $currency, CarbonImmutable::today(), $data['fx_rate_e8'] ?? null);
            $lines = $this->lines($data['lines'] ?? []);
            $total = array_sum(array_column($lines, 'amount_cents'));

            $fields = [
                'title' => mb_substr(trim((string) $data['title']), 0, 120), 'reason' => trim((string) $data['reason']), 'needed_by' => $data['needed_by'] ?? null,
                'party_id' => $supplier?->id, 'currency' => $currency, 'fx_rate_e8' => $rate, 'tax_inclusive' => (bool) ($data['tax_inclusive'] ?? false),
                'total_cents' => $total, 'base_total_cents' => $this->ledger->toBase($context, $total, $currency, $rate),
            ];

            try {
                return DB::transaction(function () use ($context, $by, $data, $order, $token, $fields, $lines) {
                    if ($order === null) {
                        $saved = PurchaseOrder::query()->create($context->ownerAttributes() + $fields + ['created_by' => $by->id, 'client_token' => $token]);
                    } else {
                        $saved = $this->lock($order);
                        if ($saved->status !== 'draft') {
                            throw new PurchasesException('Only a draft can be changed. Copy this request to a new one instead.', 'bad_state');
                        }
                        if (isset($data['expected_version']) && (int) $data['expected_version'] !== $saved->version) {
                            throw new PurchasesException('Someone else changed this request while you had it open. Open it again to see their version, then make your change.', 'stale');
                        }
                        $saved->fill($fields + ['version' => $saved->version + 1])->save();
                        $saved->lines()->delete();
                    }

                    foreach ($lines as $i => $line) {
                        PurchaseOrderLine::query()->create($context->ownerAttributes() + $line + ['purchase_order_id' => $saved->id, 'line_no' => $i + 1]);
                    }

                    return $saved->unsetRelation('lines');
                });
            } catch (UniqueConstraintViolationException $e) {
                return ($token ? PurchaseOrder::query()->where('client_token', $token)->first() : null) ?? throw $e;
            }
        });
    }

    public function deleteDraft(PurchaseOrder $order): void
    {
        $this->change($order, function (PurchaseOrder $locked) {
            if ($locked->status !== 'draft') {
                throw new PurchasesException('Only a draft can be deleted. Cancel this one instead: it stays on record.', 'bad_state');
            }
            $locked->delete();
        });
    }

    public function submit(User $by, PurchaseOrder $order): PurchaseOrder
    {
        return $this->change($order, function (PurchaseOrder $locked) use ($by) {
            if (in_array($locked->status, ['awaiting_approval', 'approved', 'ordered'], true)) {
                return;
            }
            if ($locked->status !== 'draft') {
                throw new PurchasesException('This request is '.$locked->status.' and cannot be sent for approval.', 'bad_state');
            }
            if ($locked->total_cents <= 0) {
                throw new PurchasesException('Say what it is expected to cost: the approval depends on the amount.', 'empty');
            }

            $context = $locked->ledgerContext();
            $locked->fill(['submitted_by' => $by->id, 'submitted_at' => now(), 'rejection_reason' => null]);

            // Someone who may not enter bills never commits the business's money alone: with no rule for the amount, an approver still decides.
            $always = ! (LedgerAccess::for($by, $context)?->can(Capability::EnterBill) ?? false);
            if (! $always && ! ApprovalService::requiresApproval('purchase', $locked->approvalAmountCents(), $locked->approvalCurrency(), $context)) {
                $locked->fill(['status' => 'approved'])->save();

                return;
            }

            $locked->fill(['status' => 'awaiting_approval'])->save();
            $this->approvals->request($by, $locked, always: $always);
        });
    }

    /** Called by the approvals engine, inside its transaction. */
    public function approvalDecided(PurchaseOrder $order, ApprovalRequest $request): void
    {
        $this->change($order, function (PurchaseOrder $locked) use ($request) {
            if ($locked->status !== 'awaiting_approval') {
                return;
            }

            $locked->fill($request->status === ApprovalRequest::APPROVED ? ['status' => 'approved'] : [
                'status' => 'draft', 'rejection_reason' => $request->status === ApprovalRequest::REJECTED ? mb_substr((string) $request->reason, 0, 1000) : null,
            ])->save();
        });
    }

    public function withdraw(User $by, PurchaseOrder $order): PurchaseOrder
    {
        return $this->change($order, function (PurchaseOrder $locked) use ($by) {
            if ($locked->status === 'draft') {
                return;
            }
            if ($locked->status !== 'awaiting_approval') {
                throw new PurchasesException('This has already been decided. Copy it to a new request to change it.', 'bad_state');
            }

            $pending = $this->approvals->latestFor($locked);
            $locked->fill(['status' => 'draft'])->save();
            if ($pending?->isPending()) {
                $this->approvals->cancel($by, $pending, 'Withdrawn by the person who asked');
            }
        });
    }

    /**
     * @param  array<string, mixed>  $data  party_id, expected_on, delivery_address, supplier_note
     */
    public function place(User $by, PurchaseOrder $order, array $data): PurchaseOrder
    {
        return $this->change($order, function (PurchaseOrder $locked) use ($by, $data) {
            if ($locked->status === 'ordered') {
                return; // pressed twice: one order, one number
            }
            if ($locked->status !== 'approved') {
                throw new PurchasesException('Only an approved request can be ordered.', 'bad_state');
            }

            $chosen = (int) ($data['party_id'] ?? 0) ?: $locked->party_id;
            if ($locked->party_id !== null && $chosen !== $locked->party_id) {
                throw new PurchasesException('This was approved for '.$locked->party?->name.'. Copy it to a new request to buy from someone else.', 'supplier_changed');
            }
            $supplier = $this->supplier((int) $chosen);
            $context = $locked->ledgerContext();
            $today = CarbonImmutable::today();

            if ($this->numbering->peek('purchase_order', $today, $context) === null) {
                $this->numbering->configure('purchase_order', 'PO', 5, true, $context);
            }

            $locked->fill([
                'party_id' => $supplier->id, 'number' => $this->numbering->next('purchase_order', $today, $context), 'status' => 'ordered',
                'ordered_on' => $today->toDateString(), 'ordered_at' => now(), 'ordered_by' => $by->id, 'expected_on' => $data['expected_on'] ?? null,
                'delivery_address' => $data['delivery_address'] ?? null, 'supplier_note' => $data['supplier_note'] ?? null,
                ...$this->renderer->snapshots($context, $supplier),
            ])->save();
        });
    }

    /** Queue the email. The row says it was asked for; only the job says it was handed to the mail system. */
    /** The log mailer only writes to a file: with it nothing reaches a supplier, so the page must not say that it does. */
    public static function canEmail(): bool
    {
        return config('mail.default') !== 'log';
    }

    public function send(PurchaseOrder $order, string $to, ?string $message): PurchaseOrder
    {
        if (! self::canEmail()) {
            throw new PurchasesException('Dot.Finance does not send email yet. Download the order as a PDF and send it yourself.', 'no_email');
        }

        return $this->change($order, function (PurchaseOrder $locked) use ($to, $message) {
            if ($locked->status !== 'ordered') {
                throw new PurchasesException('Only an open order can be sent.', 'bad_state');
            }
            if ($locked->isSending()) {
                throw new PurchasesException('It is already on its way to '.$locked->sent_to.'.', 'sending');
            }

            $locked->fill(['sent_to' => $to, 'send_requested_at' => now(), 'sent_at' => null, 'send_error' => null])->save();
            SendPurchaseOrder::dispatch($locked->id, $locked->user_id, $locked->team_id, $message);
        });
    }

    public function close(User $by, PurchaseOrder $order, string $reason): PurchaseOrder
    {
        return $this->end($by, $order, 'closed', ['ordered'], 'Only an order can be closed.', $reason);
    }

    public function cancel(User $by, PurchaseOrder $order, string $reason): PurchaseOrder
    {
        return $this->end($by, $order, 'cancelled', ['approved', 'ordered'], 'Only an approved request or an open order can be cancelled.', $reason);
    }

    /** @param list<string> $from */
    private function end(User $by, PurchaseOrder $order, string $to, array $from, string $refusal, string $reason): PurchaseOrder
    {
        return $this->change($order, function (PurchaseOrder $locked) use ($by, $to, $from, $refusal, $reason) {
            if ($locked->status === $to) {
                return;
            }
            if (! in_array($locked->status, $from, true)) {
                throw new PurchasesException($refusal, 'bad_state');
            }
            if ($to === 'cancelled' && $locked->receipts()->whereNull('undone_at')->exists()) {
                throw new PurchasesException('Some of it has already arrived, so it cannot be cancelled. Close it instead, and say what did not come.', 'has_receipts');
            }
            $locked->fill(['status' => $to, 'ended_reason' => mb_substr(trim($reason), 0, 255), 'ended_at' => now(), 'ended_by' => $by->id])->save();
        });
    }

    /** @param callable(PurchaseOrder): void $change */
    private function change(PurchaseOrder $order, callable $change): PurchaseOrder
    {
        return LedgerContext::run($order->ledgerContext(), fn () => DB::transaction(function () use ($order, $change) {
            $locked = $this->lock($order);
            $change($locked);

            return $locked;
        }));
    }

    private function lock(PurchaseOrder $order): PurchaseOrder
    {
        return PurchaseOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
    }

    private function supplier(int $id): Party
    {
        $party = Party::query()->find($id);
        if ($party === null || ! $party->isSupplier() || $party->status !== 'active') {
            throw new PurchasesException('Choose a supplier from this ledger (an archived or customer-only record cannot be ordered from).', 'bad_supplier');
        }

        return $party;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array{description: string, quantity_e4: int, unit_price_cents: int, amount_cents: int}>
     */
    private function lines(array $rows): array
    {
        $out = [];

        foreach (array_values($rows) as $i => $row) {
            $n = $i + 1;
            $description = trim((string) ($row['description'] ?? ''));
            if ($description === '') {
                throw new PurchasesException("Line {$n}: say what is needed.", 'line');
            }
            try {
                $quantity = BillLine::parseQuantity((string) ($row['quantity'] ?? '1'));
            } catch (\InvalidArgumentException) {
                throw new PurchasesException("Line {$n}: the quantity must be a number above zero.", 'line');
            }
            $price = (int) ($row['unit_price_cents'] ?? 0);
            if ($price < 0 || $price > intdiv(self::LINE_CEILING_CENTS * 10_000, $quantity)) {
                throw new PurchasesException("Line {$n}: that price is too large.", 'line');
            }

            $out[] = ['description' => mb_substr($description, 0, 255), 'quantity_e4' => $quantity, 'unit_price_cents' => $price, 'amount_cents' => intdiv($quantity * $price + 5_000, 10_000)];
        }

        return $out === [] ? throw new PurchasesException('Add at least one line: what is needed, how many, and the expected price.', 'empty') : $out;
    }
}
