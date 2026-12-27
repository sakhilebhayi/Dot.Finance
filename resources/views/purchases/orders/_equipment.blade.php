{{-- Equipment that has arrived, and the way to the asset register in Dot.Assets. Vars: $equipmentLinks --}}
<x-fx.panel title="Equipment for the asset register">
    <p>This equipment is here. Add it to Dot.Assets so you know where it is and who has it. The details are filled in for you there.</p>
    <ul class="fx-list">
        @foreach ($equipmentLinks as $e)
        <li>{{ $e['description'] }}, {{ $e['delivered'] }} here. <a class="fx-link" href="{{ $e['url'] }}">Add to Dot.Assets<span class="sr-only">: {{ $e['description'] }}</span></a></li>
        @endforeach
    </ul>
</x-fx.panel>
