<x-app-layout title="Purchase orders">
<x-fx.page-head title="Purchase orders" :sub="$ownOnly ? 'What you have asked for, and what became of it.' : 'What someone has asked to buy, and what has been ordered. Nothing reaches the books until the supplier\'s bill does.'">
    <x-slot name="actions">@can('create', \App\Models\Purchases\PurchaseOrder::class)<x-fx.button :href="route('purchases.orders.create')" variant="primary" icon="plus">Ask for something</x-fx.button>@endcan</x-slot>
</x-fx.page-head>
@can('view-finance') @include('purchases._nav') @endcan
<x-fx.flash />
<x-fx.errors />

<form method="GET" action="{{ route('purchases.orders.index') }}" role="search" class="fx-row fx-row--3">
    <x-fx.select name="status" id="orders-status" label="Show" optional>
        <option value="">Everything</option>
        @foreach (\App\Models\Purchases\PurchaseOrder::STATUSES as $value => $label)<option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>@endforeach
    </x-fx.select>
    @unless ($ownOnly)<x-fx.select name="mine" id="orders-mine" label="Asked for by" optional>
        <option value="">Anyone</option>
        <option value="1" @selected($filters['mine'])>Me</option>
    </x-fx.select>@endunless
    <x-fx.field label="Number, name or supplier" for="orders-q" optional><x-dot.filter-search name="q" id="orders-q" label="Number, name or supplier" :value="$filters['q']" maxlength="100" placeholder="Search orders" /></x-fx.field>
    <div class="fx-formactions"><x-fx.button icon="search">Filter</x-fx.button></div>
</form>

<x-fx.panel flush>
@if ($orders->isEmpty())
    @if (array_filter($filters))
    <x-fx.empty title="Nothing matches.">Change the filter to see more.</x-fx.empty>
    @else
    <x-fx.empty title="Nothing has been asked for yet.">Say what is needed and what it should cost. Once it is approved it becomes a numbered order you can send to the supplier.</x-fx.empty>
    @endif
@else
<x-fx.table caption="Purchase requests and orders, newest first">
    <thead><tr><th scope="col">What for</th><th scope="col">Supplier</th><th scope="col">Asked for by</th><th scope="col">Expected</th><th scope="col">Status</th><th scope="col" class="is-num">Total</th></tr></thead>
    <tbody>
    @foreach ($orders as $order)
        <tr>
            <td data-label="What for" class="is-lead"><a class="fx-link fx-cell-main" href="{{ route('purchases.orders.show', $order) }}">{{ $order->title }}</a><div class="fx-cell-sub">{{ $order->displayNumber() }}</div></td>
            <td data-label="Supplier">{{ $order->party?->name ?? 'Not chosen' }}</td>
            <td data-label="Asked for by">{{ $order->requester?->name ?? 'A former member' }}</td>
            <td data-label="Expected">{{ ($order->expected_on ?? $order->needed_by)?->format('j M Y') ?? 'No date' }}</td>
            <td data-label="Status">@include('purchases.orders._status')</td>
            <td data-label="Total" class="is-num"><x-fx.money :cents="$order->total_cents" :currency="$order->currency" /></td>
        </tr>
    @endforeach
    </tbody>
</x-fx.table>
{{ $orders->links() }}
@endif
</x-fx.panel>
</x-app-layout>
