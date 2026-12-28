<?php

use App\Console\Commands\Billing\PushEvents;
use App\Console\Commands\Billing\SweepSubscriptions;
use App\Console\Commands\Billing\VerifyAudit;
use App\Console\Commands\GenerateInsights;
use App\Console\Commands\GenerateRecurringTransactions;
use App\Console\Commands\GigEscrow\FlushOutbox;
use App\Console\Commands\Gl\PostPending;
use App\Console\Commands\Gl\Verify;
use App\Console\Commands\Intelligence\RunNotifications;
use App\Console\Commands\Intelligence\ScanInsights;
use App\Console\Commands\Licences\PushOutbox;
use App\Console\Commands\Licences\ReplayWebhooks;
use App\Console\Commands\Ops\BackupCheck;
use App\Console\Commands\PruneImports;
use App\Console\Commands\PruneReportExports;
use App\Console\Commands\PublishMetrics;
use App\Console\Commands\Purchases\GenerateRecurringBills;
use App\Console\Commands\ReportActivityToInfoDot;
use App\Console\Commands\RetryFailedMail;
use App\Console\Commands\Sales\CheckReceivables;
use App\Console\Commands\Sales\ExpireQuotes;
use App\Console\Commands\Sales\RunRecurring;
use App\Console\Commands\Sales\SendReminders;
use App\Console\Commands\Tax\RefreshCalendar;
use App\Jobs\QueueHeartbeat;
use App\Models\Billing\BillingIdempotencyKey;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// SCHEDULE MAP (R-44 integration, D-1209; tests/Feature/Integration/ScheduleTest enforces: one command per minute, every command
// withoutOverlapping and onOneServer). Times are server time:
//   00:05 recurring transactions  00:10 Sundays weekly insight  00:30 prune imports  01:30 repeating invoices  01:45 expire quotes
//   02:10 post pending journals   02:40 verify the books        02:50 receivables check
//   03:00 recurring bills (drafts) -> 03:10 findings scan (reads them)  03:20 prune report exports  04:00 publish metrics
//   05:30 tax calendar (creates reminder records)  07:00 notifications (delivers them)  07:30 customer payment reminders
// Generate each user's weekly AI Insight from their real reserve-runway
// figures. See docs/superpowers/specs/2026-08-09-weekly-insight-generator-design.md.
// This is this repo's first scheduled command -- establishes rather than
// follows an existing schedule convention.
Schedule::command(GenerateInsights::class)
    ->weeklyOn(0, '00:10')
    ->withoutOverlapping()
    ->onOneServer();

// Generate any recurring transaction occurrences due today, across all
// users -- daily rather than matching each transaction's own cadence,
// since a recurring transaction can be due at any interval (daily through
// yearly) and this just checks "is next_occurrence_date <= today" each run.
Schedule::command(GenerateRecurringTransactions::class)
    ->dailyAt('00:05')
    ->withoutOverlapping()
    ->onOneServer();

// Staged CSV uploads that were previewed but never imported are deleted after a day.
Schedule::command(PruneImports::class)
    ->dailyAt('00:30')
    ->withoutOverlapping()
    ->onOneServer();

// The journals' safety net: post anything the cash ledger changed that explicit posting missed, then prove
// the books still tie out. A failing verify exits non-zero, which the scheduler watchdog reports.
Schedule::command(PostPending::class)
    ->dailyAt('02:10')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command(Verify::class)
    ->dailyAt('02:40')
    ->withoutOverlapping()
    ->onOneServer();

// R-44 intelligence: refresh every ledger's findings after the nightly integrity checks, then send the scheduled
// notifications (approvals waiting, tax deadlines, overdue summary, new warnings) in the morning. Both are idempotent.
Schedule::command(ScanInsights::class)
    ->dailyAt('03:10')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command(RunNotifications::class)
    ->dailyAt('07:00')
    ->withoutOverlapping()
    ->onOneServer();

// R-44 integrations: the daily aggregate snapshot for Dot.Analytics. Does nothing until its url and secret are set.
Schedule::command(PublishMetrics::class)
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->onOneServer();

// --- purchases ---
// Make the draft bills that recurring-bill schedules have come due for (idempotent per schedule and period).
Schedule::command(GenerateRecurringBills::class)
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->onOneServer();
// --- end purchases ---

// --- sales ---
// Payment reminders (each is sent once: the log's unique key makes every run safe), repeating invoices (one per template and
// period), quotes past their date, and the proof that receivables still equal the books (a difference exits non-zero).
Schedule::command(RunRecurring::class)->dailyAt('01:30')->withoutOverlapping()->onOneServer();
Schedule::command(ExpireQuotes::class)->dailyAt('01:45')->withoutOverlapping()->onOneServer();
// EA-5 (F-04, E-04): report exports are financial files and were never pruned; failed reminder and notification emails are queued again.
// Pruning is not on the essential cron list, so it stays paused under the owner order until the cron is restarted; the mail retry is.
Schedule::command(PruneReportExports::class)->dailyAt('04:31')->withoutOverlapping()->onOneServer();
Schedule::command(RetryFailedMail::class)->hourlyAt(9)->withoutOverlapping()->onOneServer();
// Digital office O4: the company's overdue invoices, bills due and waiting approvals for its office on InfoDot, hourly. On the
// essential list (config/dot_cron.php), as for Dot.Tasks, Dot.HR and Dot.Projects.
Schedule::command(ReportActivityToInfoDot::class)->hourlyAt(11)->withoutOverlapping()->onOneServer();
Schedule::command(SendReminders::class)->dailyAt((string) config('sales.reminders.time', '07:30'))->withoutOverlapping()->onOneServer();
Schedule::command(CheckReceivables::class)->dailyAt('02:50')->withoutOverlapping()->onOneServer();
// --- end sales ---

// --- tax ---
// Regenerate each ledger's tax calendar and create the reminder records that are due. Sends nothing; the Intelligence
// module delivers the records.
Schedule::command(RefreshCalendar::class)
    ->dailyAt('05:30')
    ->withoutOverlapping()
    ->onOneServer();
// --- end tax ---

// --- ops ---
// The watchdog for scripts/ops/backup.sh: fails (and so reaches the scheduler watchdog) when the newest backup set is missing, too
// old, incomplete or no longer matches its checksums. Does nothing until BACKUP_DIR is set.
Schedule::command(BackupCheck::class)
    ->dailyAt('08:15')
    ->withoutOverlapping()
    ->onOneServer();
// EA-6 (O-02): the two heartbeats the watchdog reads (their names match the 'heartbeat' entry of config/dot_cron.php 'always', so they run
// under the essential-only order too).
Schedule::call(fn () => Cache::forever('dot.scheduler_heartbeat', now()->toIso8601String()))->everyMinute()->name('scheduler-heartbeat')->withoutOverlapping()->onOneServer();
Schedule::job(new QueueHeartbeat)->everyFiveMinutes()->name('queue-heartbeat')->withoutOverlapping()->onOneServer();
// --- end ops ---

// R-53: the safety net under the licence confirmation queue. Minutes picked so no other command starts in them.
Schedule::command(PushOutbox::class)
    ->cron('7,17,27,37,47,57 * * * *')
    ->withoutOverlapping()
    ->onOneServer();

// Central billing 2a: replay Paystack events that arrived before what they are about, expire old ones, clear old stored bodies.
Schedule::command(ReplayWebhooks::class)
    ->cron('19,49 * * * *')
    ->withoutOverlapping()
    ->onOneServer();

// Central billing 2b: Billing API v1 idempotency answers are kept 24 hours.
Schedule::command('model:prune', ['--model' => [BillingIdempotencyKey::class]])->dailyAt('04:44')->withoutOverlapping()->onOneServer();

// Central billing 2f: deliver billing events to platforms, and turn ended periods and expired grace into events.
Schedule::command(PushEvents::class)->cron('6,16,36,56 * * * *')->withoutOverlapping()->onOneServer();
Schedule::command(SweepSubscriptions::class)->hourlyAt(26)->withoutOverlapping()->onOneServer();
Schedule::command(VerifyAudit::class)->dailyAt('05:22')->withoutOverlapping()->onOneServer();

// R-76: the retry path for gig escrow events to InfoDot. Every event is first delivered inline by the request that made it, so this is
// only the safety net (and is paused while the host runs essential-only cron). Minutes picked so no other command starts in them.
Schedule::command(FlushOutbox::class)
    ->cron('3,13,23,33,43,53 * * * *')
    ->withoutOverlapping()
    ->onOneServer();
