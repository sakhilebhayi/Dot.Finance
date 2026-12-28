<?php

namespace App\Http\Controllers\Purchases;

use App\Enums\Capability;
use App\Models\Purchases\BillLine;
use App\Models\Purchases\PurchaseOrder;
use App\Models\Purchases\PurchaseOrderLine;
use App\Models\Purchases\StockItem;
use App\Rules\MoneyAmount;
use App\Services\Controls\ApprovalService;
use App\Services\InfoDot\InfoDotWorkLinks;
use App\Services\Purchases\DeliveredEquipment;
use App\Services\Purchases\PurchaseLedger;
use App\Services\Purchases\PurchaseMatch;
use App\Services\Purchases\PurchaseOrderRenderer;
use App\Services\Purchases\PurchaseOrderWorkflow;
use App\Services\Purchases\PurchaseReceiving;
use App\Services\Purchases\PurchasesException;
use App\Services\Purchases\StockKeeping;
use App\Services\Shared\FxMath;
use App\Support\Money;
use App\Support\OutgoingMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Purchase requests and orders. The state rules live in PurchaseOrderWorkflow, who may act in PurchaseOrderPolicy. */
class PurchaseOrderController extends PurchasesController
{
    public function __construct(private readonly PurchaseOrderWorkflow $workflow) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', PurchaseOrder::class);

        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(PurchaseOrder::STATUSES))], 'q' => ['nullable', 'string', 'max:100'], 'mine' => ['nullable', 'boolean'],
        ]) + ['status' => null, 'q' => null, 'mine' => null];

        $orders = PurchaseOrder::query()->visibleTo($this->user($request))->with(['party', 'requester:id,name'])
            ->when($filters['status'], fn ($q, $status) => $q->where('status', $status))
            ->when($filters['mine'], fn ($q) => $q->where('created_by', $request->user()->id))
            ->when(trim((string) $filters['q']) !== '', function ($q) use ($filters) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($filters['q'])).'%';
                $q->where(fn ($w) => $w->whereRaw("LOWER(number) LIKE LOWER(?) ESCAPE '\\'", [$like])->orWhereRaw("LOWER(title) LIKE LOWER(?) ESCAPE '\\'", [$like])
                    ->orWhereHas('party', fn ($p) => $p->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '\\'", [$like])));
            })
            ->orderByDesc('id')->paginate(25)->withQueryString();

        return view('purchases.orders.index', ['orders' => $orders, 'filters' => $filters, 'ownOnly' => ! $this->gate(Capability::ViewFinance)]);
    }

    /** A new request: empty, or a copy of an earlier one (?from=), which is how something already decided is changed. */
    public function create(Request $request): View
    {
        $this->authorize('create', PurchaseOrder::class);

        $from = $request->integer('from') ? PurchaseOrder::query()->find($request->integer('from')) : null;
        if ($from === null) {
            return $this->form(new PurchaseOrder(['currency' => $this->baseCurrency()]), []);
        }
        $this->authorize('view', $from);

        return $this->form(new PurchaseOrder($from->only(['title', 'reason', 'currency', 'tax_inclusive', ...($this->gate(Capability::ViewFinance) ? ['party_id'] : [])])), $this->rowsOf($from));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', PurchaseOrder::class);
        $data = $this->validated($request);

        return $this->attempt(function () use ($request, $data) {
            $order = $this->workflow->saveDraft($this->ledger(), $this->user($request), $data);
            app(InfoDotWorkLinks::class)->attach($request, $order);

            return $this->afterSave($request, $order);
        });
    }

    public function show(Request $request, PurchaseOrder $purchaseOrder, ApprovalService $approvals, PurchaseOrderRenderer $renderer, PurchaseMatch $match): View
    {
        $this->authorize('view', $purchaseOrder);
        $purchaseOrder->load(['lines', 'party', 'requester', 'orderer', 'receipts.lines.orderLine', 'receipts.receiver', 'bills']);

        return view('purchases.orders.show', [
            'order' => $purchaseOrder,
            'canEmail' => OutgoingMail::isOn(),
            'replyAddress' => $renderer->replyAddress($purchaseOrder),
            'approval' => $purchaseOrder->status === 'draft' ? null : $approvals->latestFor($purchaseOrder),
            'baseCurrency' => $this->baseCurrency(),
            'progress' => $purchaseOrder->wasOrdered() ? $match->progress($purchaseOrder) : [],
            'stockItems' => StockItem::enabled() && $purchaseOrder->status !== 'cancelled' && $this->gate(Capability::EnterBill) ? StockItem::query()->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $purchaseOrder->lines->pluck('stock_item_id')->filter()))->orderBy('name')->get(['id', 'name', 'unit']) : null,
            'equipmentLinks' => $this->gate(Capability::EnterBill) ? app(DeliveredEquipment::class)->links($this->user($request), $purchaseOrder) : [],
            'receiptToken' => Str::uuid()->toString(),
            'suppliers' => $purchaseOrder->status === 'approved' ? $this->suppliers() : collect(),
            'deliveryAddress' => $purchaseOrder->status === 'approved' ? $renderer->deliveryAddress($this->ledger()) : '',
        ]);
    }

    public function edit(PurchaseOrder $purchaseOrder): View
    {
        $this->authorize('update', $purchaseOrder);

        return $this->form($purchaseOrder, $this->rowsOf($purchaseOrder));
    }

    public function update(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->authorize('update', $purchaseOrder);
        $data = $this->validated($request, $purchaseOrder) + ['expected_version' => $request->integer('version') ?: null];

        return $this->attempt(fn () => $this->afterSave($request, $this->workflow->saveDraft($this->ledger(), $this->user($request), $data, $purchaseOrder)));
    }

    public function destroy(PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->authorize('delete', $purchaseOrder);

        return $this->attempt(function () use ($purchaseOrder) {
            $this->workflow->deleteDraft($purchaseOrder);

            return redirect()->route('purchases.orders.index')->with('status', 'The draft was deleted.');
        });
    }

    public function submit(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->authorize('submit', $purchaseOrder);

        return $this->attempt(fn () => $this->backTo($done = $this->workflow->submit($this->user($request), $purchaseOrder), $this->outcome($done)));
    }

    public function withdraw(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->authorize('withdraw', $purchaseOrder);

        return $this->attempt(fn () => $this->backTo($this->workflow->withdraw($this->user($request), $purchaseOrder), 'Taken back to draft. You can change it now.'));
    }

    public function place(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->authorize('place', $purchaseOrder);
        $data = $request->validate([
            'party_id' => ['nullable', 'integer'], 'expected_on' => ['nullable', 'date_format:Y-m-d'],
            'delivery_address' => ['nullable', 'string', 'max:500'], 'supplier_note' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->attempt(fn () => $this->backTo($done = $this->workflow->place($this->user($request), $purchaseOrder, $data), 'Ordered as '.$done->number.'. Now send it to the supplier.'));
    }

    public function pdf(PurchaseOrder $purchaseOrder, PurchaseOrderRenderer $renderer): Response
    {
        $this->authorize('view', $purchaseOrder);
        abort_unless($purchaseOrder->wasOrdered(), 404);

        return response($renderer->pdf($purchaseOrder), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$renderer->filename($purchaseOrder).'"', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function send(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->authorize('place', $purchaseOrder);
        $data = $request->validate(['to' => ['required', 'email:rfc', 'max:255'], 'message' => ['nullable', 'string', 'max:2000']]);

        return $this->attempt(fn () => $this->backTo($this->workflow->send($purchaseOrder, $data['to'], $data['message'] ?? null), 'The email to '.$data['to'].' is on its way.'));
    }

    public function receive(Request $request, PurchaseOrder $purchaseOrder, PurchaseReceiving $receiving): RedirectResponse
    {
        $this->authorize('receive', $purchaseOrder);
        $data = $request->validate([
            // tomorrow: the clock here is UTC, and in South Africa the new day has already begun
            'received_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:tomorrow'], 'receipt_note' => ['nullable', 'string', 'max:500'], 'client_token' => ['nullable', 'string', 'max:60'],
            'arrived' => ['required', 'array', 'max:100'], 'arrived.*' => ['nullable', 'regex:/^\d{1,8}(\.\d{1,4})?$/'],
        ], ['arrived.*.regex' => 'Say how many arrived, as a number.']);

        return $this->attempt(function () use ($request, $purchaseOrder, $receiving, $data) {
            $receiving->record($this->user($request), $purchaseOrder, ['received_on' => $data['received_on'], 'note' => $data['receipt_note'] ?? null, 'client_token' => $data['client_token'] ?? null, 'quantities' => $data['arrived']]);

            return $this->backTo($purchaseOrder, 'Recorded what arrived.');
        });
    }

    public function undoReceipt(Request $request, PurchaseOrder $purchaseOrder, PurchaseReceiving $receiving): RedirectResponse
    {
        $this->authorize('receive', $purchaseOrder);
        $data = $request->validate(['receipt_id' => ['required', 'integer'], 'undo_reason' => ['required', 'string', 'max:255']]);

        return $this->attempt(function () use ($request, $purchaseOrder, $receiving, $data) {
            $receiving->undo($this->user($request), $purchaseOrder, (int) $data['receipt_id'], $data['undo_reason']);

            return $this->backTo($purchaseOrder, 'That delivery no longer counts. It stays on record with your reason.');
        });
    }

    /** What becomes of the goods: counted as stock, equipment the business keeps, or neither. */
    public function assignGoods(Request $request, PurchaseOrder $purchaseOrder, StockKeeping $stock): RedirectResponse
    {
        $this->authorize('place', $purchaseOrder);
        $data = $request->validate(['goes_to' => ['required', 'array', 'max:100'], 'goes_to.*' => ['nullable', 'regex:/^(equipment|\d{1,18})$/']]);

        return $this->attempt(function () use ($request, $purchaseOrder, $stock, $data) {
            $stock->assignLines($this->user($request), $purchaseOrder, $data['goes_to']);

            return $this->backTo($purchaseOrder, 'Saved where the goods go.');
        });
    }

    public function close(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->authorize('place', $purchaseOrder);

        return $this->attempt(fn () => $this->backTo($this->workflow->close($this->user($request), $purchaseOrder, $this->reason($request, 'close_reason')), 'The order is closed.'));
    }

    public function cancel(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->authorize('cancel', $purchaseOrder);

        return $this->attempt(fn () => $this->backTo(
            $done = $this->workflow->cancel($this->user($request), $purchaseOrder, $this->reason($request, 'cancel_reason')),
            $done->wasOrdered() ? 'The order is cancelled. The supplier has not been told: let them know.' : 'The request is cancelled.',
        ));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function reason(Request $request, string $field): string
    {
        return $request->validate([$field => ['required', 'string', 'max:255']], [$field.'.required' => 'Say why.'])[$field];
    }

    private function backTo(PurchaseOrder $order, string $message): RedirectResponse
    {
        return redirect()->route('purchases.orders.show', $order)->with('status', $message);
    }

    private function afterSave(Request $request, PurchaseOrder $order): RedirectResponse
    {
        if (! $request->boolean('submit_now')) {
            return $this->backTo($order, 'Saved as a draft.');
        }

        try {
            $done = $this->workflow->submit($this->user($request), $order);
        } catch (PurchasesException $e) {
            // It is saved; only the sending was refused. Show the saved draft, so pressing again cannot make a second one.
            return redirect()->route('purchases.orders.show', $order)->withErrors(['purchases' => $e->getMessage()]);
        }

        return $this->backTo($done, $this->outcome($done));
    }

    private function outcome(PurchaseOrder $order): string
    {
        return match ($order->status) {
            'awaiting_approval' => 'Sent for approval.',
            'approved' => 'No approval rule covers this amount, so it can be ordered now.',
            default => 'Saved.',
        };
    }

    private function baseCurrency(): string
    {
        return app(PurchaseLedger::class)->baseCurrencyOrDefault($this->ledger());
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?PurchaseOrder $order = null): array
    {
        $v = $request->validate([
            'title' => ['required', 'string', 'max:120'], 'reason' => ['required', 'string', 'max:2000'], 'needed_by' => ['nullable', 'date_format:Y-m-d'],
            'party_id' => ['nullable', 'integer'], 'currency' => ['nullable', 'string', 'size:3'], 'fx_rate' => ['nullable', 'regex:/^\d{1,9}(\.\d{1,8})?$/'],
            'client_token' => ['nullable', 'string', 'max:60'], 'lines' => ['required', 'array', 'min:1', 'max:100'], 'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.quantity' => ['nullable', 'regex:/^\d{1,8}(\.\d{1,4})?$/'], 'lines.*.unit_price' => ['nullable', new MoneyAmount(allowZero: true)],
        ], ['title.required' => 'Say what is needed.', 'reason.required' => 'Say why it is needed: the person who approves it reads this.'],
            ['lines.*.quantity' => 'quantity', 'lines.*.unit_price' => 'expected price', 'lines.*.description' => 'description', 'fx_rate' => 'exchange rate']);

        $lines = array_map(fn (array $row) => ['description' => $row['description'], 'quantity' => $row['quantity'], 'unit_price_cents' => $row['unit_price_cents']], $this->lineRows($request));

        // Someone who does not see the books is not shown the suppliers, so they cannot name one: whoever orders it does.
        if (! $this->gate(Capability::ViewFinance)) {
            $v['party_id'] = $order?->party_id;
        }

        return ['tax_inclusive' => $request->boolean('tax_inclusive'), 'fx_rate_e8' => empty($v['fx_rate']) ? null : FxMath::parseRate($v['fx_rate']), 'lines' => $lines] + $v;
    }

    /** @return list<array{description: string, quantity: string, unit_price: string}> */
    private function rowsOf(PurchaseOrder $order): array
    {
        return $order->lines->map(fn (PurchaseOrderLine $l) => ['description' => $l->description, 'quantity' => BillLine::formatQuantity($l->quantity_e4), 'unit_price' => Money::toDecimalString($l->unit_price_cents)])->values()->all();
    }

    /** @param list<array<string, string>> $lines */
    private function form(PurchaseOrder $order, array $lines): View
    {
        return view('purchases.orders.form', [
            'order' => $order, 'lines' => $lines, 'suppliers' => $this->gate(Capability::ViewFinance) ? $this->suppliers() : null, 'currencies' => $this->currencies(), 'baseCurrency' => $this->baseCurrency(),
            'token' => $order->exists ? null : Str::uuid()->toString(), 'ordersThemselves' => $this->gate(Capability::EnterBill),
        ]);
    }
}
