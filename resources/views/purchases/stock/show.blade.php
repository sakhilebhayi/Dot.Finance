@php
    use App\Models\Purchases\StockMovement;
    $line = $lastDelivery?->receiptLine;
    $lastOrder = $line?->receipt->order;
@endphp
<x-app-layout :title="$item->name">
<x-fx.page-head :title="$item->name" :sub="$item->amount($onHand).' on record'.($item->kept_at ? ', kept at '.$item->kept_at : '')">
    <x-slot name="actions">@include('purchases.stock._status')
        @can('update', $item)<x-fx.button :href="route('purchases.stock.edit', $item)" icon="pencil">Edit</x-fx.button>@endcan
    </x-slot>
</x-fx.page-head>
@include('purchases._nav')
<x-fx.flash />
<x-fx.errors />
@if ($onHand < 0)<div class="fx-notice" role="note"><x-fx.icon name="info" /><p>The record says fewer than none, usually because a delivery was undone after some of it was used. Count what is there and the record is put right.</p></div>@endif

<div class="fx-grid fx-grid--split">
<div class="fx-stack">
    <x-fx.panel title="What happened to it" flush>
    @if ($movements->isEmpty())
        <x-fx.empty title="Nothing recorded yet.">Deliveries, use and counts show here, newest first.</x-fx.empty>
    @else
        <x-fx.table caption="Every change to the count of {{ $item->name }}, newest first">
            <thead><tr><th scope="col">What</th><th scope="col">Day</th><th scope="col">Recorded by</th><th scope="col" class="is-num">Change</th></tr></thead>
            <tbody>@foreach ($movements as $m)
            @php $order = $m->receiptLine?->receipt->order; @endphp
            <tr>
                <td data-label="What" class="is-lead"><span class="fx-cell-main">{{ StockMovement::KINDS[$m->kind] }}</span>
                    @if ($order && \App\Models\Purchases\PurchaseOrder::enabled())<div class="fx-cell-sub"><a class="fx-link" href="{{ route('purchases.orders.show', $order) }}">Order {{ $order->number }}</a></div>@endif
                    @if ($m->note)<div class="fx-cell-sub">{{ $m->note }}</div>@endif</td>
                <td data-label="Day">{{ $m->happened_on->format('j M Y') }}</td>
                <td data-label="Recorded by">{{ $m->recorder?->name ?? 'A former member' }}</td>
                <td data-label="Change" class="is-num"><span class="fx-figure">{{ $m->quantity_e4 > 0 ? '+' : '' }}{{ $item->amount($m->quantity_e4) }}</span></td>
            </tr>@endforeach</tbody>
        </x-fx.table>
        {{ $movements->links() }}
    @endif
    </x-fx.panel>
</div>
<div class="fx-stack">
    @if ($item->is_active) @can('update', $item)
    <x-fx.panel title="Record a change">
        <form method="POST" action="{{ route('purchases.stock.move', $item) }}" class="fx-form">@csrf
            <input type="hidden" name="client_token" value="{{ $token }}">
            <x-fx.select name="kind" id="move-kind" label="What happened">
                <optgroup label="Went out">@foreach (StockMovement::OUT as $kind)<option value="{{ $kind }}" @selected(old('kind') === $kind)>{{ StockMovement::KINDS[$kind] }}</option>@endforeach</optgroup>
                <optgroup label="Came in">@foreach (StockMovement::IN as $kind)<option value="{{ $kind }}" @selected(old('kind') === $kind)>{{ StockMovement::KINDS[$kind] }}</option>@endforeach</optgroup>
            </x-fx.select>
            <x-fx.input name="quantity" id="move-quantity" :label="'How many ('.$item->unit.')'" inputmode="decimal" figure required maxlength="13" />
            <x-fx.input name="happened_on" id="move-on" type="date" label="On" :value="now()->toDateString()" required />
            <x-fx.input name="note" id="move-note" label="Note" optional maxlength="255" />
            <x-fx.button variant="primary" icon="check">Record it</x-fx.button>
        </form>
    </x-fx.panel>
    <x-fx.panel title="Count it">
        <form method="POST" action="{{ route('purchases.stock.count', $item) }}" class="fx-form">@csrf
            <input type="hidden" name="client_token" value="{{ $token.'-c' }}">
            <x-fx.input name="counted" id="count-counted" :label="'How many are there ('.$item->unit.')'" inputmode="decimal" figure required maxlength="13" hint="Count what is on the shelf now. Any difference is recorded, which also puts a mistake right." />
            <x-fx.input name="count_note" id="count-note" label="Note" optional maxlength="255" />
            <x-fx.button>Save the count</x-fx.button>
        </form>
    </x-fx.panel>
    @endcan @endif
    <x-fx.panel title="Details">
        <x-fx.statement>
            @if ($item->code)<x-fx.statement-row label="Your code">{{ $item->code }}</x-fx.statement-row>@endif
            <x-fx.statement-row label="Low at">{{ $item->low_at_e4 === null ? 'Not set' : $item->amount($item->low_at_e4) }}</x-fx.statement-row>
            @if ($line)<x-fx.statement-row label="Last delivered">{{ $lastDelivery->happened_on->format('j M Y') }}</x-fx.statement-row>
            <x-fx.statement-row label="From">{{ $lastOrder->party?->name }}</x-fx.statement-row>
            <x-fx.statement-row :label="'Price for one, '.($lastOrder->tax_inclusive ? 'including' : 'excluding').' VAT'"><x-fx.money :cents="$line->orderLine->unit_price_cents" :currency="$lastOrder->currency" /></x-fx.statement-row>@endif
        </x-fx.statement>
        @if ($line && \App\Models\Purchases\PurchaseOrder::enabled()) @can('create', \App\Models\Purchases\PurchaseOrder::class)<x-slot name="foot"><a class="fx-link" href="{{ route('purchases.orders.create', ['from' => $lastOrder->id]) }}">Ask for the same again</a></x-slot> @endcan @endif
    </x-fx.panel>
    @can('update', $item)
    <x-fx.panel :title="$item->is_active ? 'No longer keeping it?' : 'Keeping it again?'">
        <form method="POST" action="{{ route('purchases.stock.keep', $item) }}" class="fx-form">@csrf<input type="hidden" name="keep" value="{{ $item->is_active ? 0 : 1 }}">
            <p>{{ $item->is_active ? 'It leaves your lists. Its history stays on record.' : 'It comes back to your lists with its history.' }}</p>
            <x-fx.button>{{ $item->is_active ? 'Stop keeping it' : 'Keep it again' }}</x-fx.button></form>
    </x-fx.panel>
    @endcan
</div>
</div>
</x-app-layout>
