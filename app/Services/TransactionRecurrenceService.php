<?php

namespace App\Services;

use App\Models\RecurringRule;
use App\Models\Transaction;
use App\Services\Accounting\Exceptions\PeriodClosed;
use App\Services\Accounting\GlSync;
use App\Support\Ledger\LedgerContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The schedule behind recurring rules: when the next occurrence falls, what the
 * scheduler writes into the ledger, and what pausing, resuming, stopping and
 * editing a rule do to the next date.
 *
 * Occurrence n of a rule is start_date + n * interval (never "previous + interval"),
 * so a rule that began on the 31st lands on the last day of short months and goes
 * back to the 31st afterwards instead of drifting to the 28th for good.
 */
class TransactionRecurrenceService
{
    /**
     * Generate every occurrence currently due, in every ledger (each person's and each
     * company's), one ledger at a time. Returns the number of transactions created.
     *
     * The scheduler has no signed-in person, so each ledger is named explicitly.
     */
    public function generateDueOccurrences(): int
    {
        $created = 0;

        foreach (LedgerContext::owningRowsIn('recurring_rules', liveOnly: true) as $context) {
            $created += LedgerContext::run($context, function () use ($context) {
                $rules = RecurringRule::query()->forContext($context)
                    ->whereNull('paused_at')
                    ->whereNull('ended_at')
                    ->whereNotNull('next_occurrence_date')
                    ->where('next_occurrence_date', '<', now()->addDay()->toDateString())
                    ->whereHas('account', fn ($q) => $q->forContext($context)->whereNull('accounts.deleted_at'))
                    ->get();

                return $rules->sum(function (RecurringRule $rule) {
                    try {
                        return $this->catchUp($rule);
                    } catch (PeriodClosed $e) {
                        // Kept for any other refusal that escapes catchUp(). A closed period no longer does: catchUp()
                        // skips that occurrence, writes the later ones and keeps the rule's date on the blocked one.
                        Log::warning("Recurring rule {$rule->id} skipped: ".$e->getMessage());

                        return 0;
                    }
                });
            });
        }

        return $created;
    }

    /**
     * Generate every occurrence a single rule owes, one per period until its
     * next date is in the future (or past its end date). Catches up a rule that
     * missed several runs, e.g. because the scheduler was down.
     */
    public function catchUp(RecurringRule $rule): int
    {
        $created = 0;
        $today = now()->startOfDay();

        DB::transaction(function () use ($rule, $today, &$created) {
            // Re-read the rule under a row lock: a worker that loaded it a moment ago may be
            // working from a stale next_occurrence_date, and a second runner would otherwise
            // write the same dates again. The loser of the race waits here, then sees the date
            // the winner advanced to and has nothing left to do.
            $locked = RecurringRule::query()->forContext($rule->ledgerContext())->lockForUpdate()->find($rule->id);

            if ($locked === null || $locked->paused_at !== null || $locked->ended_at !== null) {
                return;
            }

            $rule->setRawAttributes($locked->getAttributes(), true);

            // The first occurrence the books refused (closed period). Later occurrences in open months are still written;
            // the rule's next date stays on the blocked one so it is retried, and is never skipped over silently.
            $blocked = null;

            while ($rule->next_occurrence_date !== null && $rule->next_occurrence_date->lte($today)) {
                if ($rule->end_date !== null && $rule->next_occurrence_date->gt($rule->end_date)) {
                    break;
                }

                // Belt and braces next to the unique index (transactions_rule_date_unique): an
                // occurrence that already exists for this date is never written again.
                $exists = Transaction::query()->forContext($rule->ledgerContext())
                    ->where('recurring_rule_id', $rule->id)
                    ->where('date', $rule->next_occurrence_date->toDateString())
                    ->exists();

                if (! $exists) {
                    try {
                        // A savepoint of its own: a refused occurrence rolls back only itself.
                        DB::transaction(function () use ($rule) {
                            $transaction = Transaction::create($rule->ledgerOwner() + [
                                'account_id' => $rule->account_id,
                                'category_id' => $rule->category_id,
                                'description' => $rule->description,
                                'amount_cents' => $rule->amount_cents,
                                'currency' => $rule->currency,
                                'type' => $rule->type,
                                'date' => $rule->next_occurrence_date,
                                'notes' => $rule->notes,
                                'recurring_rule_id' => $rule->id,
                            ]);

                            app(GlSync::class)->transaction($transaction);
                        });

                        $created++;
                    } catch (PeriodClosed $e) {
                        $blocked ??= $rule->next_occurrence_date->copy();
                        Log::warning("Recurring rule {$rule->id}: occurrence {$rule->next_occurrence_date->toDateString()} skipped: ".$e->getMessage());
                    }
                }

                $rule->next_occurrence_date = $this->nextAfter($rule->start_date, $rule->recurrence_type, $rule->recurrence_interval, $rule->next_occurrence_date);
            }

            if ($blocked !== null) {
                $rule->next_occurrence_date = $blocked;
            } elseif ($rule->end_date !== null && $rule->next_occurrence_date !== null && $rule->next_occurrence_date->gt($rule->end_date)) {
                $rule->next_occurrence_date = null;
                $rule->ended_at = now();
            }

            // Advancing the date is bookkeeping, not an edit: it is recorded by the
            // transactions it created, so it does not write its own audit row.
            $rule->saveQuietly();
        });

        return $created;
    }

    /** Occurrence $n of a series (n = 0 is the start date itself). */
    public function occurrenceAt(Carbon $start, string $type, int $interval, int $n): Carbon
    {
        $date = $start->copy()->startOfDay();
        $steps = $n * max(1, $interval);

        return match ($type) {
            'daily' => $date->addDays($steps),
            'weekly' => $date->addWeeks($steps),
            'monthly' => $date->addMonthsNoOverflow($steps),
            'yearly' => $date->addYearsNoOverflow($steps),
            default => $date->addMonthsNoOverflow($steps),
        };
    }

    /** The first occurrence strictly after $after. */
    public function nextAfter(Carbon $start, string $type, int $interval, Carbon $after): Carbon
    {
        $interval = max(1, $interval);
        $start = $start->copy()->startOfDay();
        $after = $after->copy()->startOfDay();

        if ($start->gt($after)) {
            return $start;
        }

        $span = (int) floor($start->diffInDays($after, true));
        $n = match ($type) {
            'daily' => intdiv($span, $interval),
            'weekly' => intdiv($span, 7 * $interval),
            'monthly' => intdiv((int) floor($start->diffInMonths($after, true)), $interval),
            'yearly' => intdiv((int) floor($start->diffInYears($after, true)), $interval),
            default => 0,
        };
        $n = max(0, $n - 1);

        while ($this->occurrenceAt($start, $type, $interval, $n)->lte($after)) {
            $n++;
        }

        return $this->occurrenceAt($start, $type, $interval, $n);
    }

    /**
     * The next date after $from for a given rule: used when a rule is created
     * to find its first scheduled occurrence.
     */
    public function advance(Carbon $from, string $type, int $interval): Carbon
    {
        return $this->occurrenceAt($from, $type, $interval, 1);
    }

    public function pause(RecurringRule $rule): void
    {
        if ($rule->isEnded() || $rule->paused_at !== null) {
            return;
        }

        $rule->update(['paused_at' => now()]);
    }

    /**
     * Resuming skips the periods that passed while paused: nothing is
     * back-filled. The next occurrence is the first date on the rule's cadence
     * from today forward.
     */
    public function resume(RecurringRule $rule): void
    {
        if ($rule->paused_at === null || $rule->isEnded()) {
            return;
        }

        $next = $this->nextAfter($rule->start_date, $rule->recurrence_type, $rule->recurrence_interval, now()->startOfDay()->subDay());

        if ($rule->end_date !== null && $next->gt($rule->end_date)) {
            $rule->update(['paused_at' => null, 'next_occurrence_date' => null, 'ended_at' => now()]);

            return;
        }

        $rule->update(['paused_at' => null, 'next_occurrence_date' => $next]);
    }

    /**
     * Stop the series. With no date it ends today: nothing further is generated.
     * With a date, occurrences up to and including it are still generated.
     */
    public function stop(RecurringRule $rule, ?Carbon $endDate = null): void
    {
        $endDate = ($endDate ?? now())->copy()->startOfDay();
        $next = $rule->next_occurrence_date;
        $finished = $next === null || $next->gt($endDate);

        $rule->update([
            'end_date' => $endDate,
            'next_occurrence_date' => $finished ? null : $next,
            'ended_at' => $finished ? now() : null,
            'paused_at' => $finished ? null : $rule->paused_at,
        ]);
    }

    /**
     * Apply an edit. Changing how often it repeats re-bases the schedule on the
     * last entry already in the ledger and recomputes the next occurrence (never
     * in the past); anything else just changes what is generated from now on.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function update(RecurringRule $rule, array $attributes): void
    {
        $cadenceChanged = ($attributes['recurrence_type'] ?? $rule->recurrence_type) !== $rule->recurrence_type
            || (int) ($attributes['recurrence_interval'] ?? $rule->recurrence_interval) !== $rule->recurrence_interval;

        $rule->fill($attributes);

        if ($cadenceChanged && $rule->next_occurrence_date !== null) {
            $lastEntry = Transaction::query()->forContext($rule->ledgerContext())->where('recurring_rule_id', $rule->id)->max('date');
            $base = $lastEntry ? Carbon::parse(substr((string) $lastEntry, 0, 10)) : $rule->start_date;

            $rule->start_date = $base;
            $rule->next_occurrence_date = $this->nextAfter($base, $rule->recurrence_type, $rule->recurrence_interval, $base->copy()->max(now()->startOfDay()->subDay()));

            if ($rule->end_date !== null && $rule->next_occurrence_date->gt($rule->end_date)) {
                $rule->next_occurrence_date = null;
                $rule->ended_at = now();
            }
        }

        $rule->save();
    }
}
