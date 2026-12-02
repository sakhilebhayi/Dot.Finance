<?php

namespace App\Jobs;

use App\Services\Intelligence\FinanceNotifier;
use App\Services\Sales\Reminders;
use App\Support\Ledger\LedgerContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * EA-5 (E-04, E-05): sends one tracked email (a customer payment reminder or an internal notification) off the request and the
 * scheduler run. The row it belongs to was written first, as "queued"; this job sends it inside the right ledger and marks it sent. A
 * transient mail failure is retried with a growing wait; only when the retries are used up is the row marked failed (with a plain
 * reason, never the server's text), and `finance:mail:retry` can put it back in the queue.
 */
class SendTrackedMail implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 4;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function __construct(public string $kind, public int $rowId, public ?int $userId, public ?int $teamId)
    {
        $this->afterCommit();
    }

    public function handle(Reminders $reminders, FinanceNotifier $notifier): void
    {
        LedgerContext::run(LedgerContext::fromOwner($this->userId, $this->teamId), function () use ($reminders, $notifier): void {
            $this->kind === 'reminder' ? $reminders->deliver($this->rowId) : $notifier->deliverMail($this->rowId);
        });
    }

    public function failed(Throwable $e): void
    {
        LedgerContext::run(LedgerContext::fromOwner($this->userId, $this->teamId), function () use ($e): void {
            $this->kind === 'reminder' ? app(Reminders::class)->markFailed($this->rowId, $e) : app(FinanceNotifier::class)->markMailFailed($this->rowId, $e);
        });
    }
}
