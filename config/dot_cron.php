<?php

// Owner order 2026-11-27: until the whole Dot ecosystem is built, the shared host runs only scheduled work that
// sends email and notifications (plus queue workers that deliver queued mail and the heartbeats the watchdogs
// read). Everything else, nightly backups included, is paused. Restart: DOT_CRON_ESSENTIAL_ONLY=false, then
// `php artisan config:cache`. See App\Support\EssentialCron and `php artisan dot:cron-status`.
return [
    'essential_only' => (bool) env('DOT_CRON_ESSENTIAL_ONLY', true),

    // Kept on every platform: queue workers deliver queued email and notifications; heartbeats keep the
    // scheduler watchdogs quiet.
    'always' => [
        'queue:work',
        'heartbeat',
    ],

    // This platform's scheduled jobs that send email or notifications (matched against the command or name).
    'essential' => [
        'finance:notifications:run',
        'sales:send-reminders',
        // Tries reminder and notice emails that failed in the last three days again, hourly.
        'finance:mail:retry',
        // Repeating invoices and bills a business has set up. They create documents and email nobody. Restarted by the owner's order.
        'sales:run-recurring',
        'finance:purchases:recurring-bills',
        // Digital office O4: feeds the company's office on InfoDot, as for Dot.Tasks, Dot.HR and Dot.Projects. Remove this line to
        // pause it with the other jobs.
        'finance:report-activity',
    ],
];
