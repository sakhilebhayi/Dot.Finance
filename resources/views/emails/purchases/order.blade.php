@component('mail::message')
# Purchase order {{ $order->number }}

@if ($body)
{{ $body }}

@endif
{{ $businessName }} would like to order the goods or services in the attached PDF, for **{{ \App\Support\Money::format((int) $order->total_cents, $order->currency) }}** {{ $order->tax_inclusive ? 'including' : 'excluding' }} VAT.@if ($order->expected_on) Please deliver by {{ $order->expected_on->format('j F Y') }}.@endif

Please put the number {{ $order->number }} on your invoice.

Thank you,<br>
{{ $businessName }}
@endcomponent
