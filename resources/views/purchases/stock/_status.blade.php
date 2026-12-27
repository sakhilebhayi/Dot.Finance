@if (! $item->is_active)<x-fx.pill>No longer kept</x-fx.pill>
@elseif ($onHand < 0)<x-fx.pill kind="variance">Needs a count</x-fx.pill>
@elseif ($item->isLow())<x-fx.pill kind="variance">Running low</x-fx.pill>
@elseif ($onHand === 0)<x-fx.pill>None left</x-fx.pill>
@else<x-fx.pill>In stock</x-fx.pill>@endif
