<x-guest-layout title="Payment reminders">
    <div class="fx-legal">
        <x-authentication-card-logo />
        <h1>Payment reminders</h1>
        @if ($done)
            <p role="status">Done. You will not get payment reminder emails from this supplier any more. Invoices you already received are still due.</p>
        @else
            <p>Stop payment reminder emails from this supplier? Invoices you already received are still due.</p>
            <form method="POST" action="{{ $url }}">
                @csrf
                <button type="submit" class="fx-btn">Stop reminders</button>
            </form>
        @endif
    </div>
</x-guest-layout>
