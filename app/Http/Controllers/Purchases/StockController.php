<?php

namespace App\Http\Controllers\Purchases;

use App\Models\Purchases\StockItem;
use App\Models\Purchases\StockMovement;
use App\Services\Purchases\StockKeeping;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** The things a business keeps count of. The rules live in StockKeeping, who may act in StockItemPolicy. */
class StockController extends PurchasesController
{
    private const SHOW = ['low' => 'Running low', 'put_away' => 'No longer kept'];

    public function __construct(private readonly StockKeeping $stock) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', StockItem::class);
        $filters = $request->validate(['show' => ['nullable', Rule::in(array_keys(self::SHOW))], 'q' => ['nullable', 'string', 'max:100']]) + ['show' => null, 'q' => null];

        $items = StockItem::query()->withOnHand()
            ->when($filters['show'] === 'low', fn ($q) => $q->runningLow())
            ->when($filters['show'] !== 'low', fn ($q) => $q->where('is_active', $filters['show'] !== 'put_away'))
            ->when(trim((string) $filters['q']) !== '', function ($q) use ($filters) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($filters['q'])).'%';
                $q->where(fn ($w) => $w->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '\\'", [$like])->orWhereRaw("LOWER(code) LIKE LOWER(?) ESCAPE '\\'", [$like]));
            })
            ->orderBy('name')->paginate(50)->withQueryString();

        return view('purchases.stock.index', ['items' => $items, 'filters' => $filters, 'choices' => self::SHOW]);
    }

    public function create(): View
    {
        $this->authorize('create', StockItem::class);

        return view('purchases.stock.form', ['item' => new StockItem, 'token' => Str::uuid()->toString()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', StockItem::class);
        $data = $this->validated($request);

        return $this->attempt(fn () => $this->backTo($this->stock->saveItem($this->ledger(), $this->user($request), $data), 'Added to your stock.'));
    }

    public function show(StockItem $stockItem): View
    {
        $this->authorize('view', $stockItem);

        return view('purchases.stock.show', [
            'item' => $stockItem, 'onHand' => $stockItem->onHandE4(),
            'movements' => $stockItem->movements()->with(['recorder:id,name', 'receiptLine.receipt.order.party', 'receiptLine.orderLine'])->paginate(25),
            'lastDelivery' => $stockItem->movements()->where('kind', 'delivery')->whereHas('receiptLine.receipt', fn ($q) => $q->whereNull('undone_at'))->with(['receiptLine.receipt.order.party', 'receiptLine.orderLine'])->first(),
            'token' => Str::uuid()->toString(),
        ]);
    }

    public function edit(StockItem $stockItem): View
    {
        $this->authorize('update', $stockItem);

        return view('purchases.stock.form', ['item' => $stockItem, 'token' => null]);
    }

    public function update(Request $request, StockItem $stockItem): RedirectResponse
    {
        $this->authorize('update', $stockItem);
        $data = $this->validated($request);

        return $this->attempt(fn () => $this->backTo($this->stock->saveItem($this->ledger(), $this->user($request), $data, $stockItem), 'Saved.'));
    }

    public function move(Request $request, StockItem $stockItem): RedirectResponse
    {
        $this->authorize('update', $stockItem);
        $data = $request->validate([
            'kind' => ['required', Rule::in([...StockMovement::OUT, ...StockMovement::IN])], 'quantity' => ['required', 'string', 'max:20'],
            // tomorrow: the clock here is UTC, and in South Africa the new day has already begun
            'happened_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:tomorrow'], 'note' => ['nullable', 'string', 'max:255'], 'client_token' => ['nullable', 'string', 'max:60'],
        ], ['quantity.required' => 'Say how many.', 'kind.required' => 'Say what happened to it.']);

        return $this->attempt(function () use ($request, $stockItem, $data) {
            $this->stock->move($this->user($request), $stockItem, $data);

            return $this->backTo($stockItem, 'Recorded. There are now '.$stockItem->amount($stockItem->onHandE4()).'.');
        });
    }

    public function count(Request $request, StockItem $stockItem): RedirectResponse
    {
        $this->authorize('update', $stockItem);
        $data = $request->validate(['counted' => ['required', 'string', 'max:20'], 'count_note' => ['nullable', 'string', 'max:255'], 'client_token' => ['nullable', 'string', 'max:60']], ['counted.required' => 'Say how many you counted. Nothing left is 0.']);

        return $this->attempt(function () use ($request, $stockItem, $data) {
            $difference = $this->stock->count($this->user($request), $stockItem, $data['counted'], $data['count_note'] ?? null, $data['client_token'] ?? null)->quantity_e4;

            return $this->backTo($stockItem, match (true) {
                $difference === 0 => 'Your count agrees with the record.',
                $difference > 0 => 'Counted. That is '.$stockItem->amount($difference).' more than the record said.',
                default => 'Counted. That is '.$stockItem->amount(-$difference).' fewer than the record said.',
            });
        });
    }

    public function putAway(Request $request, StockItem $stockItem): RedirectResponse
    {
        $this->authorize('update', $stockItem);
        $keep = $request->boolean('keep');
        $this->stock->setActive($stockItem, $keep);

        return $this->backTo($stockItem, $keep ? 'You are keeping this again.' : 'No longer kept. Its history stays on record.');
    }

    private function backTo(StockItem $item, string $message): RedirectResponse
    {
        return redirect()->route('purchases.stock.show', $item)->with('status', $message);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $number = ['nullable', 'regex:/^\d{1,8}(\.\d{1,4})?$/'];

        return $request->validate([
            'name' => ['required', 'string', 'max:120'], 'code' => ['nullable', 'string', 'max:40'], 'unit' => ['required', 'string', 'max:20'], 'low_at' => $number,
            'kept_at' => ['nullable', 'string', 'max:120'], 'opening' => $number, 'client_token' => ['nullable', 'string', 'max:60'],
        ], ['name.required' => 'Say what it is.', 'unit.required' => 'Say what you count it in, for example bags or kg.', 'low_at.regex' => 'Type a number, for example 10.', 'opening.regex' => 'Type how many as a number, for example 12 or 2.5.']);
    }
}
