@php $seesBooks = auth()->user()->can('view-finance'); @endphp
<x-app-layout :title="$order->title">
<x-fx.page-head :title="$order->title" :sub="($order->number ? 'Purchase order '.$order->number.', asked for by ' : 'Asked for by ').($order->requester?->name ?? 'a former member')">
    <x-slot name="actions">@include('purchases.orders._status')
        @can('update', $order)<x-fx.button :href="route('purchases.orders.edit', $order)" icon="pencil">Edit</x-fx.button>@endcan
        @if ($order->wasOrdered() && $seesBooks)<x-fx.button :href="route('purchases.orders.pdf', $order)" icon="download">Download PDF</x-fx.button>@endif
    </x-slot>
</x-fx.page-head>
@can('view-finance') @include('purchases._nav') @endcan
<x-fx.flash />
<x-fx.errors />
@if ($order->status === 'draft' && $order->rejection_reason)<x-fx.panel title="Sent back"><p>{{ $order->rejection_reason }}</p></x-fx.panel>@endif
@if ($order->ended_reason)<x-fx.panel :title="$order->status === 'closed' ? 'Why it was closed' : 'Why it was cancelled'"><p>{{ $order->ended_reason }}</p></x-fx.panel>@endif

<div class="fx-grid fx-grid--split">
<div class="fx-stack">
    <x-fx.panel title="What is being bought" flush>
        <x-fx.table caption="Lines of this {{ $order->wasOrdered() ? 'order' : 'request' }}">
            <thead><tr><th scope="col">Description</th><th scope="col" class="is-num">How many</th>@if ($order->wasOrdered())<th scope="col" class="is-num">Arrived</th>@if ($seesBooks)<th scope="col" class="is-num">Billed</th>@endif@endif<th scope="col" class="is-num">Price for one</th><th scope="col" class="is-num">Amount</th></tr></thead>
            <tbody>@foreach ($order->lines as $l)<tr>
                <td data-label="Description" class="is-lead"><span class="fx-cell-main">{{ $l->description }}</span></td>
                <td data-label="How many" class="is-num"><span class="fx-figure">{{ $l->quantity() }}</span></td>
                @if ($order->wasOrdered())<td data-label="Arrived" class="is-num"><span class="fx-figure">{{ \App\Models\Purchases\BillLine::formatQuantity($progress[$l->id]['received']) }}</span></td>
                @if ($seesBooks)<td data-label="Billed" class="is-num"><span class="fx-figure">{{ \App\Models\Purchases\BillLine::formatQuantity($progress[$l->id]['billed']) }}</span></td>@endif @endif
                <td data-label="Price for one" class="is-num"><x-fx.money :cents="$l->unit_price_cents" :currency="$order->currency" /></td>
                <td data-label="Amount" class="is-num"><x-fx.money :cents="$l->amount_cents" :currency="$order->currency" /></td>
            </tr>@endforeach</tbody>
        </x-fx.table>
    </x-fx.panel>
    @if ($order->wasOrdered()) @include('purchases.orders._receiving') @endif
    @if ($stockItems !== null && in_array($order->status, ['approved', 'ordered', 'closed'], true)) @include('purchases.orders._goods') @endif
    @if ($equipmentLinks !== []) @include('purchases.orders._equipment') @endif
    <x-fx.panel title="Why it is needed"><p style="white-space: pre-line">{{ $order->reason }}</p></x-fx.panel>
    @include('purchases._approval', ['approval' => $approval])
</div>
<div class="fx-stack">
    <x-fx.panel title="Details">
        <x-fx.statement>
            <x-fx.statement-row label="Supplier">@if ($order->party && $seesBooks)<a class="fx-link" href="{{ route('purchases.suppliers.show', $order->party_id) }}">{{ $order->party->name }}</a>@elseif ($order->party){{ $order->party->name }} @else Not chosen @endif</x-fx.statement-row>
            @if ($order->needed_by)<x-fx.statement-row label="Needed by">{{ $order->needed_by->format('j M Y') }}</x-fx.statement-row>@endif
            @if ($order->ordered_on)<x-fx.statement-row label="Ordered">{{ $order->ordered_on->format('j M Y') }}</x-fx.statement-row>@endif
            @if ($order->orderer)<x-fx.statement-row label="Ordered by">{{ $order->orderer->name }}</x-fx.statement-row>@endif
            @if ($order->expected_on)<x-fx.statement-row label="Expected">{{ $order->expected_on->format('j M Y') }}</x-fx.statement-row>@endif
            <x-fx.statement-row :label="'Total '.($order->tax_inclusive ? 'including' : 'excluding').' VAT'" kind="total"><x-fx.money :cents="$order->total_cents" :currency="$order->currency" /></x-fx.statement-row>
            @if ($order->currency !== $baseCurrency)<x-fx.statement-row :label="'In '.$baseCurrency"><x-fx.money :cents="$order->base_total_cents" :currency="$baseCurrency" /></x-fx.statement-row>@endif
        </x-fx.statement>
    </x-fx.panel>

    @if ($order->status === 'draft') @can('submit', $order)
    <x-fx.panel title="Send it on">
        <form method="POST" action="{{ route('purchases.orders.submit', $order) }}">@csrf<x-fx.button variant="primary" icon="send">Send the request</x-fx.button></form>
        <x-slot name="foot"><form method="POST" action="{{ route('purchases.orders.destroy', $order) }}" data-fx-confirm="Delete this draft request?" data-fx-confirm-label="Delete">@csrf @method('DELETE')<x-fx.button variant="danger" icon="trash-2">Delete draft</x-fx.button></form></x-slot>
    </x-fx.panel>
    @endcan @endif

    @if ($order->status === 'awaiting_approval') @can('withdraw', $order)
    <x-fx.panel title="Need to change it?"><form method="POST" action="{{ route('purchases.orders.withdraw', $order) }}">@csrf<x-fx.button>Take back to draft</x-fx.button></form></x-fx.panel>
    @endcan @endif

    @if ($order->status === 'approved') @can('place', $order)
    <x-fx.panel title="Place the order">
        <form method="POST" action="{{ route('purchases.orders.place', $order) }}" class="fx-form" data-fx-confirm="Place this order? It gets a number and cannot be edited afterwards." data-fx-confirm-label="Place the order">@csrf
            @if ($order->party_id)<p>It was approved for {{ $order->party?->name }}.</p>@else
            <x-fx.select name="party_id" id="place-party" label="Supplier" required><option value="">Choose a supplier</option>@foreach ($suppliers as $s)<option value="{{ $s->id }}" @selected((int) old('party_id') === $s->id)>{{ $s->name }}</option>@endforeach</x-fx.select>@endif
            <x-fx.input name="expected_on" id="place-expected" type="date" label="Deliver by" :value="$order->needed_by?->toDateString()" optional />
            <x-fx.textarea name="delivery_address" id="place-address" label="Deliver to" :value="$deliveryAddress" rows="4" maxlength="500" optional />
            <x-fx.textarea name="supplier_note" id="place-note" label="Note to the supplier" rows="2" maxlength="1000" optional hint="Printed on the order." />
            <x-fx.button variant="primary" icon="check">Place the order</x-fx.button>
        </form>
    </x-fx.panel>
    @endcan @endif

    @if ($order->status === 'ordered') @can('place', $order)
    <x-fx.panel title="Send it to the supplier">
        @if ($order->sent_at)<p>Emailed to {{ $order->sent_to }} on {{ $order->sent_at->format('j M Y') }}.</p>
        @elseif ($order->send_error)<p>{{ $order->send_error }}</p>
        @elseif ($order->isSending())<p>The email to {{ $order->sent_to }} is on its way.</p>
        @elseif ($order->send_requested_at)<p>The email to {{ $order->sent_to }} was never confirmed as sent. Send it again.</p>@endif
        @if (! $canEmail)
        <p>Dot.Finance does not send email yet. Download the order as a PDF and send it to the supplier yourself.</p>
        <x-fx.button :href="route('purchases.orders.pdf', $order)" variant="primary" icon="download">Download the order</x-fx.button>
        @elseif ($replyAddress === null)
        <p>Your supplier's reply goes to your business, so it needs an email address first. <a class="fx-link" href="{{ route('sales.profile.edit') }}">Add it to the business profile</a></p>
        @elseif (! $order->isSending())
        <form method="POST" action="{{ route('purchases.orders.send', $order) }}" class="fx-form">@csrf
            <x-fx.input name="to" id="send-to" type="email" label="Email address" :value="$order->sent_to ?? $order->party?->email" required maxlength="255" />
            <x-fx.textarea name="message" id="send-message" label="Message" rows="3" maxlength="2000" optional hint="The order goes along as a PDF." />
            <x-fx.button :variant="$order->sent_at ? 'secondary' : 'primary'" icon="send">{{ $order->sent_at ? 'Send it again' : 'Email the order' }}</x-fx.button>
        </form>
        @endif
    </x-fx.panel>
    <x-fx.panel title="Finished with it?">
        <form method="POST" action="{{ route('purchases.orders.close', $order) }}" class="fx-form">@csrf<x-fx.input name="close_reason" id="close-reason" label="Why you are closing it" required maxlength="255" hint="For example: everything has arrived." /><x-fx.button>Close the order</x-fx.button></form>
    </x-fx.panel>
    @endcan @endif

    @if (in_array($order->status, ['approved', 'ordered']) && $order->receipts->whereNull('undone_at')->isEmpty()) @can('cancel', $order)
    <x-fx.panel title="Not going ahead?">
        <form method="POST" action="{{ route('purchases.orders.cancel', $order) }}" class="fx-form" data-fx-confirm="Cancel this {{ $order->wasOrdered() ? 'order? The supplier is not told: let them know yourself.' : 'request?' }}" data-fx-confirm-label="Cancel it">@csrf<x-fx.input name="cancel_reason" id="cancel-reason" label="Why you are cancelling it" required maxlength="255" /><x-fx.button variant="danger" icon="ban">Cancel the {{ $order->wasOrdered() ? 'order' : 'request' }}</x-fx.button></form>
    </x-fx.panel>
    @endcan @endif

    @if ($order->status !== 'draft') @can('create', \App\Models\Purchases\PurchaseOrder::class)
    <x-fx.panel title="Need something different?"><p>What was sent on cannot be edited. Copy it to a new request and change that.</p><x-fx.button :href="route('purchases.orders.create', ['from' => $order->id])">Copy to a new request</x-fx.button></x-fx.panel>
    @endcan @endif
</div>
</div>
</x-app-layout>
