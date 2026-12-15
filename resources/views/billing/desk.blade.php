<x-app-layout title="Billing desk">
<x-fx.page-head title="Billing desk" sub="Billing for every Dot platform runs through Finance. Platforms register products and ask for refunds; prices, products and refunds are decided here, and every decision lands in the audit chain." />

<x-fx.errors />

<x-fx.tabs label="Billing desk" :items="[
    ['label' => 'Waiting ('.$waitingCount.')', 'href' => route('billing.desk', ['tab' => 'waiting']), 'current' => $tab === 'waiting'],
    ['label' => 'Needs a look ('.$review->count().')', 'href' => route('billing.desk', ['tab' => 'review']), 'current' => $tab === 'review'],
    ['label' => 'Audit chain', 'href' => route('billing.desk', ['tab' => 'audit']), 'current' => $tab === 'audit'],
]" />

@if ($tab === 'waiting')
    @if ($waitingCount === 0)
    <x-fx.empty title="Nothing is waiting.">Nothing is waiting. New products, price proposals and refund requests show up here.</x-fx.empty>
    @endif

    @foreach ($waitingRefunds as $refund)
    @php $payment = $refund->payment; $account = $payment->subscription?->account; @endphp
    <x-fx.panel>
        <article class="fx-request" aria-labelledby="refund-{{ $refund->id }}-title">
            <header class="fx-request__head">
                <div>
                    <h2 class="fx-request__title" id="refund-{{ $refund->id }}-title">Refund for {{ $account?->name ?? 'an unknown account' }}</h2>
                    <p class="fx-request__sub">
                        Asked by {{ $platforms[$refund->billing_platform_id] ?? 'a platform' }} {{ $refund->created_at?->diffForHumans() }}. Payment <span class="fx-figure">{{ $payment->paystack_reference }}</span>
                        was <span class="fx-figure">{{ \App\Support\Money::format($payment->amount_cents, 'ZAR') }}</span>; up to <span class="fx-figure">{{ \App\Support\Money::format($refundable[$refund->id], 'ZAR') }}</span> can still be refunded.
                    </p>
                    <p class="fx-request__sub">Reason: {{ $refund->reason }}</p>
                    @if ($refund->last_error)
                    <p class="fx-request__sub">Last try: {{ $refund->last_error }}</p>
                    @endif
                </div>
                <x-fx.money :cents="$refund->amount_cents" currency="ZAR" lead />
            </header>
            @if ($mayRefund)
            <div class="fx-request__decide">
                <form method="POST" action="{{ route('billing.refunds.approve', $refund) }}" class="fx-decide" data-fx-confirm="Ask Paystack to refund this payment? The money goes back to the customer's card or account." data-fx-confirm-label="Ask Paystack">
                    @csrf
                    <x-fx.input name="note" id="refund-approve-{{ $refund->id }}" label="Note" optional maxlength="255" :bind="false" />
                    <x-fx.button variant="primary" icon="check">Approve refund<span class="sr-only"> for {{ $account?->name }}</span></x-fx.button>
                </form>
                <form method="POST" action="{{ route('billing.refunds.reject', $refund) }}" class="fx-decide" data-fx-confirm="Reject this refund? The platform is told your reason." data-fx-confirm-label="Reject">
                    @csrf
                    <x-fx.input name="note" id="refund-reject-{{ $refund->id }}" label="Why you are rejecting it" required maxlength="255" :bind="false" />
                    <x-fx.button variant="danger" icon="ban">Reject<span class="sr-only"> refund for {{ $account?->name }}</span></x-fx.button>
                </form>
            </div>
            @else
            <div class="fx-notice" role="note"><x-fx.icon name="info" /><p>Only someone allowed to approve payments in this ledger can decide refunds.</p></div>
            @endif
        </article>
    </x-fx.panel>
    @endforeach

    @if ($proposals->isNotEmpty())
    <x-fx.panel flush title="Price proposals" meta="Approving one ends the version before it when the new one starts">
        <x-fx.table caption="Price proposals waiting for a decision">
            <thead><tr><th scope="col">Product</th><th scope="col">Billed</th><th scope="col" class="is-num">Price</th><th scope="col">VAT</th><th scope="col">Starts</th><th scope="col">Proposed by</th><th scope="col"><span class="sr-only">Decide</span></th></tr></thead>
            <tbody>
            @foreach ($proposals as $price)
                <tr>
                    <th scope="row" data-label="Product" class="is-lead"><span class="fx-cell-main">{{ $price->product->name }}</span> <span class="fx-cell-sub">{{ $price->product->code }}, version {{ $price->version }}@if ($price->note). {{ $price->note }}@endif</span></th>
                    <td data-label="Billed">{{ ['month' => 'Monthly', 'year' => 'Yearly', 'once' => 'Once'][$price->interval] ?? $price->interval }}</td>
                    <td data-label="Price" class="is-num"><x-fx.money :cents="$price->amount_cents" :currency="$price->currency" /></td>
                    <td data-label="VAT">{{ $price->vat_inclusive ? 'Included' : 'Added' }}</td>
                    <td data-label="Starts"><span class="fx-figure">{{ $price->valid_from?->toDateString() ?? 'When approved' }}</span></td>
                    <td data-label="Proposed by">{{ $price->proposed_by }}</td>
                    <td class="is-actions">
                        <form method="POST" action="{{ route('billing.prices.approve', $price) }}" data-fx-confirm="Approve {{ $price->product->name }} at this price? Checkouts started after it starts are charged this amount; running subscriptions keep theirs." data-fx-confirm-label="Approve price">@csrf <x-fx.button size="sm" variant="primary" icon="check">Approve<span class="sr-only"> {{ $price->product->code }} version {{ $price->version }}</span></x-fx.button></form>
                        <form method="POST" action="{{ route('billing.prices.reject', $price) }}" data-fx-confirm="Reject this proposal? Nothing is charged at this price." data-fx-confirm-label="Reject">@csrf <x-fx.button size="sm">Reject<span class="sr-only"> {{ $price->product->code }} version {{ $price->version }}</span></x-fx.button></form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </x-fx.table>
    </x-fx.panel>
    @endif

    @if ($products->isNotEmpty())
    <x-fx.panel flush title="New products" meta="Registered by platforms; a product can be priced once it is approved">
        <x-fx.table caption="Products waiting for approval">
            <thead><tr><th scope="col">Product</th><th scope="col">Platform</th><th scope="col">Kind</th><th scope="col">Counted in</th><th scope="col"><span class="sr-only">Decide</span></th></tr></thead>
            <tbody>
            @foreach ($products as $product)
                <tr>
                    <th scope="row" data-label="Product" class="is-lead"><span class="fx-cell-main">{{ $product->name }}</span> <span class="fx-cell-sub">{{ $product->code }}</span></th>
                    <td data-label="Platform">{{ $product->platform->name }}</td>
                    <td data-label="Kind">{{ ucfirst(str_replace('_', ' ', $product->kind)) }}</td>
                    <td data-label="Counted in">{{ $product->unit }}</td>
                    <td class="is-actions">
                        <form method="POST" action="{{ route('billing.products.approve', $product) }}">@csrf <x-fx.button size="sm" variant="primary" icon="check">Approve<span class="sr-only"> {{ $product->code }}</span></x-fx.button></form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </x-fx.table>
    </x-fx.panel>
    @endif
@elseif ($tab === 'review')
    <x-fx.panel flush title="Subscriptions that need a look" meta="Money that did not fit, a cancelled subscription that was paid, or a renewal Finance could not stop on its own">
        @if ($review->isEmpty())
        <x-fx.empty>Nothing needs a look.</x-fx.empty>
        @else
        <x-fx.table caption="Subscriptions that need a look, latest first">
            <thead><tr><th scope="col">Business</th><th scope="col">Platform</th><th scope="col">Status</th><th scope="col" class="is-num">Each period</th><th scope="col">Paid until</th><th scope="col">Paystack</th></tr></thead>
            <tbody>
            @foreach ($review as $s)
                <tr>
                    <th scope="row" data-label="Business" class="is-lead"><span class="fx-cell-main">{{ $s->account?->name }}</span> <span class="fx-cell-sub">{{ $s->uuid }}</span></th>
                    <td data-label="Platform">{{ $s->platform?->name }}</td>
                    <td data-label="Status"><x-fx.pill :kind="in_array($s->status, ['past_due', 'cancelled', 'ended', 'abandoned'], true) ? 'variance' : 'neutral'">{{ ucfirst(str_replace('_', ' ', $s->status)) }}</x-fx.pill></td>
                    <td data-label="Each period" class="is-num"><x-fx.money :cents="$s->total_cents" currency="ZAR" /></td>
                    <td data-label="Paid until"><span class="fx-figure">{{ $s->current_period_end?->toDateString() ?? 'Not paid' }}</span></td>
                    <td data-label="Paystack"><span class="fx-figure">{{ $s->paystack_subscription_code ?? $s->paystack_reference }}</span></td>
                </tr>
            @endforeach
            </tbody>
        </x-fx.table>
        @endif
    </x-fx.panel>
@else
    <x-fx.panel>
        @if ($auditProblems === [])
        <p><x-fx.pill kind="ticked" icon="check">Intact</x-fx.pill> All {{ number_format($auditTotal) }} rows are in order and each one still matches its hash.</p>
        @else
        <p><x-fx.pill kind="variance" icon="circle-alert">Broken</x-fx.pill> The chain does not tie out. Rows were changed, removed or added outside Finance.</p>
        <ul>
            @foreach ($auditProblems as $problem)
            <li>{{ $problem }}</li>
            @endforeach
        </ul>
        @endif
    </x-fx.panel>
    <x-fx.panel flush title="Latest entries" meta="The last 100, newest first">
        @if ($auditRows->isEmpty())
        <x-fx.empty>Nothing has been recorded yet.</x-fx.empty>
        @else
        <x-fx.table caption="Billing audit chain, newest first">
            <thead><tr><th scope="col" class="is-num">Row</th><th scope="col">When (UTC)</th><th scope="col">What</th><th scope="col">On</th><th scope="col">By</th></tr></thead>
            <tbody>
            @foreach ($auditRows as $row)
                @php $by = str_starts_with($row->actor, 'user:') ? ($people[(int) substr($row->actor, 5)] ?? 'A former user') : \Illuminate\Support\Str::after($row->actor, ':'); @endphp
                <tr>
                    <td data-label="Row" class="is-num"><span class="fx-figure">{{ $row->sequence }}</span></td>
                    <td data-label="When"><span class="fx-figure">{{ str_replace(['T', 'Z'], [' ', ''], $row->recorded_at) }}</span></td>
                    <th scope="row" data-label="What" class="is-lead"><span class="fx-cell-main">{{ ucfirst(str_replace(['.', '_'], ' ', $row->action)) }}</span></th>
                    <td data-label="On"><span class="fx-cell-sub">{{ $row->subject_type }}</span> <span class="fx-figure">{{ $row->subject_id }}</span></td>
                    <td data-label="By">{{ ucfirst($by) }}</td>
                </tr>
            @endforeach
            </tbody>
        </x-fx.table>
        @endif
    </x-fx.panel>
@endif
</x-app-layout>
