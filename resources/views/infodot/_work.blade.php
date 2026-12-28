@php($infodotWork = app(\App\Services\InfoDot\InfoDotWorkLinks::class)->pending(request('infodot_work', old('infodot_work')), $kind, auth()->user()))
@if ($infodotWork)
    <input type="hidden" name="infodot_work" value="{{ $infodotWork->uuid }}">
    <p class="fx-hint">For the InfoDot process step "{{ $infodotWork->title }}". When this is saved, the step follows it.@if ($help = $infodotWork->stepHelpUrl()) <a class="fx-link" href="{{ $help }}" target="_blank" rel="noopener">Help with this step</a>@endif</p>
@endif
