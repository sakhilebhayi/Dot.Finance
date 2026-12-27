{{-- What becomes of the goods. Only for whoever enters bills, while stock is on. Vars: $order, $stockItems, $progress --}}
@php $byName = $stockItems->keyBy(fn ($i) => mb_strtolower($i->name)); @endphp
<x-fx.panel title="Where the goods go">
    <form method="POST" action="{{ route('purchases.orders.goods', $order) }}" class="fx-form">@csrf
        <p>Things you use up or sell are counted as stock. Things you keep, such as a machine or a laptop, are equipment and are not counted.</p>
        @foreach ($order->lines as $l)
        @php
            $counted = $l->goes_to === 'stock' && ($progress[$l->id]['received'] ?? 0) > 0;
            // a line with the same name as a stock item is probably that item: offered, and saved only when the person presses the button
            $suggested = $l->goes_to === null ? $byName->get(mb_strtolower($l->description))?->id : null;
            $chosen = (string) old('goes_to.'.$l->id, $l->goes_to === 'stock' ? $l->stock_item_id : ($l->goes_to ?? $suggested));
        @endphp
        @if ($counted)
        <div class="fx-field"><span class="fx-label">{{ $l->description }}</span><p>Counted as <a class="fx-link" href="{{ route('purchases.stock.show', $l->stock_item_id) }}">{{ $stockItems->firstWhere('id', $l->stock_item_id)?->name }}</a>. Undo its delivery to change this.</p></div>
        @else
        <div class="fx-field">
            <label class="fx-label" for="goes-to-{{ $l->id }}">{{ $l->description }}</label>
            <select class="fx-select" id="goes-to-{{ $l->id }}" name="goes_to[{{ $l->id }}]" @if ($suggested) aria-describedby="goes-to-{{ $l->id }}-hint" @endif>
                <option value="">Not kept count of</option>
                <option value="equipment" @selected($chosen === 'equipment')>Equipment we keep</option>
                @if ($stockItems->isNotEmpty())<optgroup label="Stock">@foreach ($stockItems as $i)<option value="{{ $i->id }}" @selected($chosen === (string) $i->id)>{{ $i->name }} ({{ $i->unit }})</option>@endforeach</optgroup>@endif
            </select>
            @if ($suggested)<p class="fx-hint" id="goes-to-{{ $l->id }}-hint">Suggested because the names match. Nothing is counted until you save.</p>@endif
        </div>
        @endif
        @endforeach
        <x-fx.button icon="check">Save where they go</x-fx.button>
    </form>
    @can('create', \App\Models\Purchases\StockItem::class)<x-slot name="foot"><a class="fx-link" href="{{ route('purchases.stock.create') }}">Add a stock item</a></x-slot> @endcan
</x-fx.panel>
