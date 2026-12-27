@php
    use App\Support\Money;
    $m = fn (int $c) => Money::format($c, null);
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Purchase order {{ $order->number }}</title>
<style>@include('sales.print._styles')</style>
</head>
<body class="sd">
@if ($order->status === 'cancelled')
    <p class="banner">CANCELLED. Do not supply against this order.</p>
@endif
<table class="head"><tr>
    <td style="width:56%">
        @if ($logo)<img class="logo" src="{{ $logo }}" alt="">@endif
        <div class="name">{{ $business }}</div>
        @foreach ($buyer['address'] ?? [] as $line)<div>{{ $line }}</div>@endforeach
        @if (! empty($buyer['vat_number']))<div>VAT number {{ $buyer['vat_number'] }}</div>@endif
        @if (! empty($buyer['registration_number']))<div class="muted">Registration {{ $buyer['registration_number'] }}</div>@endif
        @if (! empty($buyer['email']))<div class="muted">{{ $buyer['email'] }}</div>@endif
        @if (! empty($buyer['phone']))<div class="muted">{{ $buyer['phone'] }}</div>@endif
    </td>
    <td>
        <h1>Purchase order</h1>
        <table class="meta" style="margin-top:8px">
            <tr><td>Number</td><td>{{ $order->number }}</td></tr>
            <tr><td>Date</td><td>{{ $order->ordered_on?->format('j F Y') }}</td></tr>
            @if ($order->expected_on)<tr><td>Deliver by</td><td>{{ $order->expected_on->format('j F Y') }}</td></tr>@endif
        </table>
    </td>
</tr></table>

<table class="parties"><tr>
    <td>
        <h2>Supplier</h2>
        <div class="name">{{ $supplier['name'] ?? '' }}</div>
        @foreach ($supplier['address'] ?? [] as $line)<div>{{ $line }}</div>@endforeach
        @if (! empty($supplier['tax_number']))<div>VAT number {{ $supplier['tax_number'] }}</div>@endif
    </td>
    <td>
        @if ($order->delivery_address)<h2>Deliver to</h2><div>{!! nl2br(e($order->delivery_address)) !!}</div>@endif
    </td>
</tr></table>

<table class="lines">
    <thead><tr><th>Description</th><th class="num">Qty</th><th class="num">Unit price</th><th class="num">Amount</th></tr></thead>
    <tbody>
    @foreach ($lines as $l)
        <tr><td>{{ $l->description }}</td><td class="num">{{ $l->quantity() }}</td><td class="num">{{ $m($l->unit_price_cents) }}</td><td class="num">{{ $m($l->amount_cents) }}</td></tr>
    @endforeach
    </tbody>
</table>

<table class="totals keep" style="width:55%; margin-left:45%">
    <tr class="grand"><td>Total {{ $order->currency }}</td><td class="num">{{ $m($order->total_cents) }}</td></tr>
    <tr><td class="muted">Prices {{ $order->tax_inclusive ? 'include' : 'exclude' }} VAT</td><td></td></tr>
</table>

@if ($order->supplier_note)<div class="block keep"><h2>Note</h2><p>{{ $order->supplier_note }}</p></div>@endif
<div class="foot">Please put the number {{ $order->number }} on your invoice.</div>
</body>
</html>
