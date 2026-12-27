<x-app-layout title="Stock">
<x-fx.page-head title="Stock" sub="What you have and how many. Deliveries on your orders are added for you; say when something is used or sold.">
    <x-slot name="actions">@can('create', \App\Models\Purchases\StockItem::class)<x-fx.button :href="route('purchases.stock.create')" variant="primary" icon="plus">Add a stock item</x-fx.button>@endcan</x-slot>
</x-fx.page-head>
@include('purchases._nav')
<x-fx.flash />
<x-fx.errors />

<form method="GET" action="{{ route('purchases.stock.index') }}" role="search" class="fx-row fx-row--3">
    <x-fx.select name="show" id="stock-show" label="Show" optional>
        <option value="">Everything you keep</option>
        @foreach ($choices as $value => $label)<option value="{{ $value }}" @selected($filters['show'] === $value)>{{ $label }}</option>@endforeach
    </x-fx.select>
    <x-fx.field label="Name or code" for="stock-q" optional><x-dot.filter-search name="q" id="stock-q" label="Name or code" :value="$filters['q']" maxlength="100" placeholder="Search stock" /></x-fx.field>
    <div class="fx-formactions"><x-fx.button icon="search">Filter</x-fx.button></div>
</form>

<x-fx.panel flush>
@if ($items->isEmpty())
    @if ($filters['show'] === 'low' && ! $filters['q'])
    <x-fx.empty title="Nothing is running low.">An item shows here when it reaches the level you set for it.</x-fx.empty>
    @elseif (array_filter($filters))
    <x-fx.empty title="Nothing matches.">Change the filter to see more.</x-fx.empty>
    @else
    <x-fx.empty title="No stock is kept here yet.">Add the things you use up or sell, with how many you have today. From then on the count follows your deliveries and what you record.</x-fx.empty>
    @endif
@else
<x-fx.table caption="Stock items by name">
    <thead><tr><th scope="col">Item</th><th scope="col">Kept at</th><th scope="col">Status</th><th scope="col" class="is-num">Low at</th><th scope="col" class="is-num">How many</th></tr></thead>
    <tbody>
    @foreach ($items as $item)
        <tr>
            <td data-label="Item" class="is-lead"><a class="fx-link fx-cell-main" href="{{ route('purchases.stock.show', $item) }}">{{ $item->name }}</a>@if ($item->code)<div class="fx-cell-sub">{{ $item->code }}</div>@endif</td>
            <td data-label="Kept at">{{ $item->kept_at ?? 'Not said' }}</td>
            <td data-label="Status">@include('purchases.stock._status', ['onHand' => $item->onHandE4()])</td>
            <td data-label="Low at" class="is-num">@if ($item->low_at_e4 !== null)<span class="fx-figure">{{ $item->amount($item->low_at_e4) }}</span>@else Not set @endif</td>
            <td data-label="How many" class="is-num"><span class="fx-figure">{{ $item->amount($item->onHandE4()) }}</span></td>
        </tr>
    @endforeach
    </tbody>
</x-fx.table>
{{ $items->links() }}
@endif
</x-fx.panel>
</x-app-layout>
