@php
    $title = $item->exists ? 'Change '.$item->name : 'Add a stock item';
    $n = fn (?int $e4) => $e4 === null ? null : \App\Models\Purchases\BillLine::formatQuantity($e4);
@endphp
<x-app-layout :title="$title">
<x-fx.page-head :title="$title" sub="Something you use up or sell and want to keep count of." />
@include('purchases._nav')
<x-fx.errors />
<form method="POST" action="{{ $item->exists ? route('purchases.stock.update', $item) : route('purchases.stock.store') }}" class="fx-form">
    @csrf
    @if ($item->exists) @method('PUT') @else <input type="hidden" name="client_token" value="{{ old('client_token', $token) }}"> @endif
    <x-fx.panel title="What it is">
        <div class="fx-form">
        <div class="fx-row fx-row--2">
            <x-fx.input name="name" id="stock-name" label="Name" :value="$item->name" maxlength="120" required />
            <x-fx.input name="unit" id="stock-unit" label="Counted in" :value="$item->unit" maxlength="20" required hint="For example: bags, boxes, kg or litres." />
        </div>
        <div class="fx-row fx-row--2">
            <x-fx.input name="code" id="stock-code" label="Your code" :value="$item->code" maxlength="40" optional />
            <x-fx.input name="kept_at" id="stock-kept" label="Where it is kept" :value="$item->kept_at" maxlength="120" optional />
        </div>
        <div class="fx-row fx-row--2">
            @unless ($item->exists)<x-fx.input name="opening" id="stock-opening" label="How many you have today" inputmode="decimal" figure optional hint="Left empty, it starts at none." />@endunless
            <x-fx.input name="low_at" id="stock-low" label="Tell me when it falls to" :value="$n($item->low_at_e4)" inputmode="decimal" figure optional hint="Leave enough for the time your supplier takes." />
        </div>
        </div>
    </x-fx.panel>
    <div class="fx-formactions">
        <x-fx.button variant="primary" icon="check">Save</x-fx.button>
        <x-fx.button :href="$item->exists ? route('purchases.stock.show', $item) : route('purchases.stock.index')">Cancel</x-fx.button>
    </div>
</form>
</x-app-layout>
