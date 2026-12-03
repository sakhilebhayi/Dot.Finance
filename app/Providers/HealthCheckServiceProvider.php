<?php

namespace App\Providers;

use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * /up answered 200 whenever PHP booted, even with the database down. The framework dispatches DiagnosingHealth before it
 * renders the page: a failing query here turns the answer into a 500 (the exception text is never shown).
 */
class HealthCheckServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(DiagnosingHealth::class, function (): void {
            DB::select('select 1');

            // EA-6 (O-17): a full disk is the commonest way a small host stops writing (the SQLite file, the logs, the sessions). Under 100 MB
            // free fails the check, so the uptime probe and the deploy smoke test see it. The free space is never shown.
            $free = @disk_free_space(storage_path());
            if ($free !== false && $free < 100 * 1024 * 1024) {
                throw new \RuntimeException('Low disk space.');
            }
        });
    }
}
