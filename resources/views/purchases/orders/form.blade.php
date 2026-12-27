@php
    $rows = array_values(old('lines', $lines));
    $target = max(3, count($rows) + ($order->exists ? 1 : 2));
    while (count($rows) < $target) { $rows[] = ['description' => '', 'quantity' => '1', 'unit_price' => '']; }
    $title = $order->exists ? 'Change this request' : 'Ask for something to be bought';
@endphp
<x-app-layout :title="$title">
<x-fx.page-head :title="$title" :sub="$ordersThemselves ? 'Say what is needed and what it should cost. If an approval rule covers the amount it goes for approval first.' : 'Say what is needed and what it should cost. Someone who may approve it decides, and then it is ordered.'" />
@can('view-finance') @include('purchases._nav') @endcan
<x-fx.errors />

<form method="POST" action="{{ $order->exists ? route('purchases.orders.update', $order) : route('purchases.orders.store') }}" class="fx-form">
    @csrf
    @if ($order->exists) @method('PUT') <input type="hidden" name="version" value="{{ $order->version }}"> @endif
    @if ($token) <input type="hidden" name="client_token" value="{{ old('client_token', $token) }}"> @endif
    @unless ($order->exists) @include('infodot._work', ['kind' => 'purchase_request']) @endunless

    <x-fx.panel title="What and why">
        <div class="fx-form">
        <div class="fx-row fx-row--2">
            <x-fx.input name="title" id="order-title" label="What is needed" :value="$order->title" maxlength="120" required />
            <x-fx.input name="needed_by" id="order-needed" type="date" label="Needed by" :value="$order->needed_by?->toDateString()" optional />
        </div>
        <x-fx.textarea name="reason" id="order-reason" label="Why it is needed" :value="$order->reason" rows="3" maxlength="2000" required hint="The person who approves it reads this. The supplier does not." />
        @if ($suppliers !== null)<x-fx.select name="party_id" id="order-party" label="Supplier" optional hint="Leave it open if you do not know yet: whoever orders it chooses.">
            <option value="">Not chosen</option>
            @foreach ($suppliers as $s)<option value="{{ $s->id }}" @selected((int) old('party_id', $order->party_id) === $s->id)>{{ $s->name }}</option>@endforeach
        </x-fx.select>@else<p class="fx-hint">If you know where to buy it, say so above. Whoever places the order chooses the supplier.</p>@endif
        </div>
    </x-fx.panel>

    <x-fx.panel title="What it should cost" flush>
        <x-fx.table caption="What is needed, how many, and the expected price of one">
            <thead><tr><th scope="col">Description</th><th scope="col" class="is-num">How many</th><th scope="col" class="is-num">Price for one</th></tr></thead>
            <tbody>
            @foreach ($rows as $i => $row)
            <tr>
                <td data-label="Description"><input class="fx-input" name="lines[{{ $i }}][description]" value="{{ $row['description'] ?? '' }}" maxlength="255" aria-label="Line {{ $i + 1 }} description"></td>
                <td data-label="How many" class="is-num"><input class="fx-input fx-input--figure" name="lines[{{ $i }}][quantity]" value="{{ $row['quantity'] ?? '1' }}" inputmode="decimal" aria-label="Line {{ $i + 1 }} how many"></td>
                <td data-label="Price for one" class="is-num"><input class="fx-input fx-input--figure" name="lines[{{ $i }}][unit_price]" value="{{ $row['unit_price'] ?? '' }}" inputmode="decimal" aria-label="Line {{ $i + 1 }} expected price for one"></td>
            </tr>
            @endforeach
            </tbody>
        </x-fx.table>
        <x-slot name="foot"><span>Empty lines are ignored. Save the draft to get more lines.</span></x-slot>
    </x-fx.panel>

    <x-fx.panel title="Prices">
        <div class="fx-row fx-row--3">
            <x-fx.select name="currency" id="order-currency" label="Currency">
                @foreach ($currencies as $c)<option value="{{ $c->code }}" @selected(old('currency', $order->currency ?: $baseCurrency) === $c->code)>{{ $c->code }}</option>@endforeach
            </x-fx.select>
            <x-fx.input name="fx_rate" id="order-fx" label="Exchange rate to {{ $baseCurrency }}" inputmode="decimal" figure optional hint="Only for another currency. Left empty, today's stored rate is used." />
            <div class="fx-field"><span class="fx-label">The prices above</span><x-fx.check name="tax_inclusive" id="order-tax" :checked="$order->tax_inclusive">include VAT</x-fx.check></div>
        </div>
    </x-fx.panel>

    <div class="fx-formactions">
        <x-fx.button variant="primary" name="submit_now" value="1" icon="send">Save and send on</x-fx.button>
        <x-fx.button>Save as draft</x-fx.button>
        <x-fx.button :href="$order->exists ? route('purchases.orders.show', $order) : route('purchases.orders.index')">Cancel</x-fx.button>
    </div>
</form>
</x-app-layout>
