<x-app-layout title="Import from Dot.Sheet">

<x-fx.page-head title="Import from Dot.Sheet">
    <x-slot name="sub">Read a sheet from a workbook that belongs to {{ $company }}. You review the rows before anything is saved, and each transaction keeps a link back to the workbook it came from. The workbook itself is not changed or copied.</x-slot>
    <x-slot name="actions"><x-fx.button :href="route('transactions.import.create')" icon="upload">Upload a CSV instead</x-fx.button></x-slot>
</x-fx.page-head>

<x-fx.flash />

@if ($problem)
<div class="fx-alert" role="alert">
    <x-fx.icon name="circle-alert" />
    <p>{{ $problem }}</p>
</div>
@else

<form method="GET" action="{{ route('transactions.import.sheet') }}" role="search" class="fx-inline fx-inline--grow">
    <x-fx.input name="search" id="transactions-import-sheet-search" label="Find a workbook" :value="$search" maxlength="100" optional />
    <x-fx.button icon="search">Find</x-fx.button>
</form>

@if ($workbooks === [])
<x-fx.empty :title="$search !== '' ? 'No workbook matches that name.' : 'No workbooks to read yet.'">
    @if ($search !== '')Check the spelling, or <a href="{{ route('transactions.import.sheet') }}">show every workbook</a>.
    @else Workbooks that belong to {{ $company }} in Dot.Sheet, and that you can open there, are listed here.
    @endif
</x-fx.empty>
@else
<form method="POST" action="{{ route('transactions.import.sheet.read') }}" class="fx-panel fx-panel__body fx-form r-stack">
    @csrf

    <x-fx.select name="account_id" id="transactions-import-sheet-account-id" label="Account" required hint="Every row in the sheet will be attached to this account, in its currency.">
        <option value="">Select account</option>
        @foreach ($accounts as $account)
        <option value="{{ $account->id }}" @selected((string) old('account_id') === (string) $account->id)>{{ $account->name }} ({{ $account->currency }})</option>
        @endforeach
    </x-fx.select>

    <x-fx.select name="source" id="transactions-import-sheet-source" label="Sheet to read" required
        :hint="'The first row must name the columns: date, description (or memo or payee), amount, and optionally category. Values are read as they show in the sheet. Up to 5 MB.'.(count($workbooks) >= 50 ? ' Showing the 50 most recently changed workbooks; find another by name above.' : '')">
        <option value="">Select a sheet</option>
        @foreach ($workbooks as $workbook)
        <optgroup label="{{ $workbook['name'] }}">
            @foreach ($workbook['sheets'] as $sheet)
            @php $value = $workbook['uuid'].':'.$sheet['id']; @endphp
            <option value="{{ $value }}" @selected(old('source') === $value)>{{ $sheet['name'] }}</option>
            @endforeach
        </optgroup>
        @endforeach
    </x-fx.select>

    <div class="fx-formactions">
        <x-fx.button :href="route('transactions.index')">Cancel</x-fx.button>
        <x-fx.button variant="primary">Preview import</x-fx.button>
    </div>
</form>
@endif
@endif

</x-app-layout>
