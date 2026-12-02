<?php

namespace App\Console\Commands;

use App\Services\Intelligence\FinanceNotifier;
use App\Services\Sales\Reminders;
use Illuminate\Console\Command;

/**
 * EA-5 (E-04): puts customer reminders and notification emails that failed in the last few days back in the queue, once the cause (the
 * mail settings, the server) is fixed. A reminder for an invoice that has since been paid is skipped when it is sent.
 */
class RetryFailedMail extends Command
{
    protected $signature = 'finance:mail:retry {--days=3 : How far back to look}';

    protected $description = 'Queue again the reminders and notification emails that failed.';

    public function handle(Reminders $reminders, FinanceNotifier $notifier): int
    {
        $days = max(1, (int) $this->option('days'));
        $this->info('Reminders requeued: '.$reminders->retryFailed($days));
        $this->info('Notification emails requeued: '.$notifier->retryFailed($days));

        return self::SUCCESS;
    }
}
