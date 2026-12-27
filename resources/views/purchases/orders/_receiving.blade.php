{{-- Deliveries and bills of an order. Vars: $order, $progress, $receiptToken --}}
@if ($order->status === 'ordered') @can('receive', $order)
<x-fx.panel title="Has something arrived?">
    <form method="POST" action="{{ route('purchases.orders.receive', $order) }}" class="fx-form">@csrf
        <input type="hidden" name="client_token" value="{{ old('client_token', $receiptToken) }}">
        @foreach ($order->lines as $l)
        @php $left = max(0, $l->quantity_e4 - $progress[$l->id]['received']); @endphp
        <div class="fx-field">
            <label class="fx-label" for="arrived-{{ $l->id }}">{{ $l->description }}</label>
            <input class="fx-input fx-input--figure" id="arrived-{{ $l->id }}" name="arrived[{{ $l->id }}]" value="{{ old('arrived.'.$l->id, \App\Models\Purchases\BillLine::formatQuantity($left)) }}" inputmode="decimal" aria-describedby="arrived-{{ $l->id }}-hint">
            <p class="fx-hint" id="arrived-{{ $l->id }}-hint">{{ $left > 0 ? \App\Models\Purchases\BillLine::formatQuantity($left).' still to come.' : 'All of it has arrived.' }}</p>
        </div>
        @endforeach
        <x-fx.input name="received_on" id="received-on" type="date" label="Arrived on" :value="now()->toDateString()" required />
        <x-fx.input name="receipt_note" id="receipt-note" label="Note" optional maxlength="500" hint="For example: one box was damaged." />
        <x-fx.button variant="primary" icon="check">Record what arrived</x-fx.button>
    </form>
</x-fx.panel>
@endcan @endif

@if ($order->receipts->isNotEmpty())
<x-fx.panel title="Deliveries">
    <ul class="fx-list">
    @foreach ($order->receipts as $r)
        <li>
            <strong>{{ $r->received_on->format('j M Y') }}</strong>, recorded by {{ $r->receiver?->name ?? 'a former member' }}@if ($r->undone_at) (undone: {{ $r->undone_reason }})@endif
            <div class="fx-cell-sub">@foreach ($r->lines as $rl){{ $rl->quantity() }} × {{ $rl->orderLine?->description }}@unless ($loop->last); @endunless @endforeach</div>
            @if ($r->note)<div class="fx-cell-sub">{{ $r->note }}</div>@endif
            @if (! $r->undone_at && $order->status === 'ordered') @can('receive', $order)
            <details class="fx-cell-sub"><summary>This is wrong</summary>
                <form method="POST" action="{{ route('purchases.orders.receipts.undo', $order) }}" class="fx-form">@csrf<input type="hidden" name="receipt_id" value="{{ $r->id }}"><x-fx.input name="undo_reason" id="undo-{{ $r->id }}" label="What is wrong with it" required maxlength="255" :bind="false" /><x-fx.button>Undo this delivery</x-fx.button></form>
            </details>
            @endcan @endif
        </li>
    @endforeach
    </ul>
</x-fx.panel>
@endif

@php $mayBill = $order->status !== 'cancelled' && auth()->user()->can('create', \App\Models\Purchases\Bill::class); @endphp
@if ($mayBill || ($seesBooks && $order->bills->isNotEmpty()))
<x-fx.panel title="Bills for this order">
    @if ($order->bills->isNotEmpty())<ul class="fx-list">@foreach ($order->bills as $b)<li><a class="fx-link" href="{{ route('purchases.bills.show', $b) }}">{{ $b->displayNumber() }}</a>, {{ $b->bill_date->format('j M Y') }}, <x-fx.money :cents="$b->total_cents" :currency="$b->currency" /></li>@endforeach</ul>
    @else<p>None yet. When the supplier's invoice comes, enter it from here and it is compared with what was ordered and what arrived.</p>@endif
    @if ($mayBill)<x-slot name="foot"><x-fx.button :href="route('purchases.bills.create', ['order' => $order->id])" icon="plus">Enter the supplier's bill</x-fx.button></x-slot>
    @endif
</x-fx.panel>
@endif
