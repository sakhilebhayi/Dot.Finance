@props(['command', 'what' => 'Repeating items'])
@if (\App\Support\EssentialCron::isPaused($command))
<div {{ $attributes->class(['fx-alert']) }} role="status">
    <x-fx.icon name="pause" />
    <p><strong>Scheduled jobs are paused on this server.</strong> {{ $what }} are not being created automatically right now, even where a schedule shows a next date. Nothing is lost: they carry on when the owner restarts the schedule. You can still add entries by hand.</p>
</div>
@endif
