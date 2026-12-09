@php($infodotWork = app(\App\Services\InfoDot\InfoDotWorkLinks::class)->pending(request('infodot_work', old('infodot_work')), $kind, auth()->user()))
@if ($infodotWork)
    <input type="hidden" name="infodot_work" value="{{ $infodotWork->uuid }}">
    <p class="fx-hint">For the InfoDot process step "{{ $infodotWork->title }}". When this is saved, the step follows it.</p>
@endif
