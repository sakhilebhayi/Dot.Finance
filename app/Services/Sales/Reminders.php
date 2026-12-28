<?php

namespace App\Services\Sales;

use App\Jobs\SendTrackedMail;
use App\Mail\SalesReminderMail;
use App\Models\Sales\SalesDocument;
use App\Models\Sales\SalesPartyPref;
use App\Models\Sales\SalesProfile;
use App\Models\Sales\SalesReminder;
use App\Models\Shared\Party;
use App\Models\User;
use App\Services\Sales\Gateways\ManualGateway;
use App\Support\Ledger\LedgerContext;
use App\Support\OutgoingMail;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * Payment reminders on a schedule: N days before the due date, on it, and N days after. Safe to run any number of
 * times a day. Each (invoice, stage, offset) has exactly one row in the reminder log, created BEFORE the mail is
 * handed over, and its unique key is what stops a second run (or a second server) from sending again; a run that
 * dies between the log row and the mail therefore skips that reminder instead of sending it twice.
 *
 * A customer can opt out, a customer without an e-mail address is logged as skipped, and a reminder is never
 * sent for an invoice that has been paid since. "Handed to the mailer" is all the log claims.
 */
final class Reminders
{
    public function __construct(
        private readonly ApplicationEngine $engine,
        private readonly ShareLinks $links,
        private readonly ManualGateway $manual,
        private readonly SalesProfiles $profiles,
    ) {}

    /** How many days late an overdue reminder may still be sent for the day it was due to go out. */
    public const CATCH_UP_DAYS = 2;

    /**
     * A reminder day missed within the catch-up window: [stage, the reminder day's offset], else [null, 0].
     *
     * @param  list<int>  $after
     * @return array{0: ?string, 1: int}
     */
    private function caughtUp(int $delta, array $after): array
    {
        for ($k = 1; $k <= self::CATCH_UP_DAYS; $k++) {
            if ($delta - $k > 0 && in_array($delta - $k, $after, true)) {
                return ['after_due', $delta - $k];
            }
        }

        return [null, 0];
    }

    /** Every ledger that has switched reminders on. @return array<string, array<string, int>> ledger key => counts */
    public function runAll(?CarbonImmutable $today = null): array
    {
        $out = [];
        foreach (LedgerContext::owningRowsIn('sales_profiles') as $context) {
            $profile = LedgerContext::run($context, fn () => SalesProfile::query()->forContext($context)->first());
            if ($profile !== null && $profile->reminders_enabled) {
                $out[$context->key()] = $this->runFor($context, $today);
            }
        }

        return $out;
    }

    /** Why this business can send no reminder at all, in words for its owner; null when it can. */
    public function blockedBecause(LedgerContext $context): ?string
    {
        return match (true) {
            ! OutgoingMail::isOn() => OutgoingMail::OFF.' Nothing was sent.',
            OutgoingMail::replyAddress($context) === null => OutgoingMail::NO_REPLY_ADDRESS,
            default => null,
        };
    }

    /**
     * While reminders are blocked nothing is sent and nothing is logged: a log row would count as the one reminder for that day.
     *
     * @return array<string, int>
     */
    public function runFor(LedgerContext $context, ?CarbonImmutable $today = null, bool $dryRun = false): array
    {
        $today ??= CarbonImmutable::today();
        $counts = ['due' => 0, 'handed_to_mailer' => 0, 'skipped_opt_out' => 0, 'skipped_no_email' => 0, 'skipped_paid' => 0, 'already_logged' => 0, 'failed' => 0];

        if (! $dryRun && $this->blockedBecause($context) !== null) {
            return $counts;
        }

        LedgerContext::run($context, function () use ($context, $today, $dryRun, &$counts) {
            $profile = $this->profiles->for($context);
            $before = (int) $profile->reminder_before_days;
            $after = $profile->reminderAfterDays();

            // Only an invoice due today, $before days from now, or a reminder-day ago can be sent a reminder today: the query asks
            // for exactly those due dates instead of reading every open invoice.
            // EA-9 (E-1): an overdue reminder whose day was missed (the scheduler paused, the host down) is still sent within CATCH_UP_DAYS: the
            // log's unique key means it goes once, and the email states the days actually late. Before-due and on-due notices are not caught up:
            // a later overdue notice covers them.
            $dueDates = array_values(array_unique(array_merge(
                [$today->toDateString()],
                $before > 0 ? [$today->addDays($before)->toDateString()] : [],
                array_map(fn (int $d) => $today->subDays($d)->toDateString(), $after),
                collect($after)->flatMap(fn (int $d) => array_map(fn (int $k) => $today->subDays($d + $k)->toDateString(), range(1, self::CATCH_UP_DAYS)))->all(),
            )));
            $documents = SalesDocument::query()->forContext($context)->open()->whereIn('due_date', $dueDates)->with('party')->lazyById(500);

            foreach ($documents as $document) {
                $delta = (int) CarbonImmutable::parse($document->due_date->toDateString())->diffInDays($today, false);   // negative: still to come
                [$stage, $offset] = match (true) {
                    $delta === 0 => ['on_due', 0],
                    $before > 0 && $delta === -$before => ['before_due', $before],
                    $delta > 0 && in_array($delta, $after, true) => ['after_due', $delta],
                    default => $this->caughtUp($delta, $after),
                };
                if ($stage === null) {
                    continue;
                }

                $counts['due']++;
                if ($dryRun) {
                    continue;
                }
                $counts[$this->handle($context, $profile, $document, $stage, $offset, $today)]++;
            }
        });

        return $counts;
    }

    /**
     * Remind one customer about every invoice that is past its due date, now (the assistant's confirmed action). It uses the
     * log, so an invoice is reminded at most once for a given number of days late: confirming twice in a day sends once.
     *
     * @return array<string, int> the same counts as runFor()
     */
    public function remindCustomer(Party $customer, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $context = $customer->ledgerContext();
        $counts = ['due' => 0, 'handed_to_mailer' => 0, 'skipped_opt_out' => 0, 'skipped_no_email' => 0, 'skipped_paid' => 0, 'already_logged' => 0, 'failed' => 0];

        if ($this->blockedBecause($context) !== null) {
            return $counts;
        }

        LedgerContext::run($context, function () use ($context, $customer, $today, &$counts) {
            $profile = $this->profiles->for($context);
            $documents = SalesDocument::query()->forContext($context)->open()->where('party_id', $customer->id)->whereNotNull('due_date')->where('due_date', '<', $today->toDateString())->with('party')->orderBy('due_date')->get();

            foreach ($documents as $document) {
                $late = (int) CarbonImmutable::parse($document->due_date->toDateString())->diffInDays($today);
                $counts['due']++;
                $counts[$this->handle($context, $profile, $document, 'after_due', $late, $today)]++;
            }
        });

        return $counts;
    }

    /** Whether a customer has asked not to be reminded. */
    public function optedOut(Party $party): bool
    {
        return (bool) SalesPartyPref::query()->forContext($party->ledgerContext())->where('party_id', $party->id)->value('reminders_opt_out');
    }

    public function setOptOut(Party $party, bool $optOut): SalesPartyPref
    {
        $context = $party->ledgerContext();
        $pref = SalesPartyPref::query()->forContext($context)->firstOrNew(['party_id' => $party->id]);
        if (! $pref->exists) {
            $pref->forceFill($context->ownerAttributes());
        }
        $pref->forceFill(['reminders_opt_out' => $optOut, 'opted_out_at' => $optOut ? now() : null])->save();

        return $pref;
    }

    /** @return string the outcome key */
    private function handle(LedgerContext $context, SalesProfile $profile, SalesDocument $document, string $stage, int $offset, CarbonImmutable $today): string
    {
        $owed = $this->engine->openBalance($document);
        if ($owed <= 0) {
            return 'skipped_paid';
        }

        $party = $document->party;
        try {
            // a savepoint, so a lost race (or a repeat run) is a clean refusal even inside someone else's transaction
            $log = DB::transaction(fn () => SalesReminder::query()->create($context->ownerAttributes() + [
                'document_id' => $document->id, 'party_id' => $document->party_id, 'stage' => $stage, 'offset_days' => $offset,
                'scheduled_for' => $today->toDateString(), 'outcome' => 'pending', 'to_address' => $party?->email,
            ]));
        } catch (UniqueConstraintViolationException) {
            return 'already_logged';
        }

        if ($party === null || $this->optedOut($party)) {
            $log->forceFill(['outcome' => 'skipped_opt_out', 'handled_at' => now()])->save();

            return 'skipped_opt_out';
        }
        if (blank($party->email)) {
            $log->forceFill(['outcome' => 'skipped_no_email', 'detail' => 'The customer has no e-mail address.', 'handled_at' => now()])->save();

            return 'skipped_no_email';
        }

        // EA-5 (E-04, E-05): the row says "queued" before anything is sent, and a job sends it (with retries). The page or the scheduler
        // run no longer waits on the mail server, and a transient failure no longer loses the reminder.
        $log->forceFill(['outcome' => 'queued', 'handled_at' => null])->save();
        try {
            SendTrackedMail::dispatch('reminder', $log->id, $context->ownerAttributes()['user_id'] ?? null, $context->ownerAttributes()['team_id'] ?? null);
        } catch (\Throwable $e) {
            report($e); // a queue that runs jobs on the spot throws a failed send back here; the job has already marked the row failed
        }

        return $log->fresh()->outcome === 'failed' ? 'failed' : 'handed_to_mailer';
    }

    /** Sends one queued reminder (called by SendTrackedMail inside the ledger). A mail error is thrown so the job retries it. */
    public function deliver(int $logId): void
    {
        $log = SalesReminder::query()->whereKey($logId)->first();
        if ($log === null || ! in_array($log->outcome, ['queued', 'failed'], true)) {
            return; // already sent, or no longer ours
        }
        if (($blocked = $this->blockedBecause($log->ledgerContext())) !== null) {
            $log->forceFill(['outcome' => 'failed', 'detail' => $blocked, 'handled_at' => now()])->save();

            return;
        }

        $document = SalesDocument::query()->find($log->document_id);
        $party = $document !== null ? Party::query()->find($document->party_id) : null;
        if ($document === null || $party === null || blank($party->email) || $this->optedOut($party)) {
            $log->forceFill(['outcome' => $party !== null && $this->optedOut($party) ? 'skipped_opt_out' : 'skipped_no_email', 'handled_at' => now()])->save();

            return;
        }

        $owed = $this->engine->openBalance($document);
        if ($owed <= 0) {
            $log->forceFill(['outcome' => 'skipped_paid', 'handled_at' => now()])->save();

            return;
        }

        $context = $document->ledgerContext();
        $profile = $this->profiles->for($context);
        $creator = User::find($document->issued_by);
        $url = $creator !== null ? $this->links->forDocument($document, $creator)['url'] : null;

        $late = $log->stage === 'after_due' && $document->due_date !== null ? max((int) $log->offset_days, (int) CarbonImmutable::parse($document->due_date->toDateString())->diffInDays(CarbonImmutable::today(), false)) : (int) $log->offset_days;

        Mail::to($party->email)->send(new SalesReminderMail($document, $log->stage, $late, $owed, $profile->displayName() ?: 'Your supplier', $url, $this->manual->instructions($document), $profile->email, $this->unsubscribeUrl($party)));

        $log->forceFill(['outcome' => 'handed_to_mailer', 'detail' => null, 'handled_at' => now()])->save();
        SalesTrail::event($document, 'reminder_sent', null, ['stage' => $log->stage, 'offset_days' => $log->offset_days, 'state' => 'handed to the mailer']);
    }

    /** The retries are used up: the row is failed, with a plain reason (never the mail server's own text, E-09). */
    public function markFailed(int $logId, \Throwable $e): void
    {
        report($e);
        SalesReminder::query()->whereKey($logId)->update(['outcome' => 'failed', 'detail' => 'The mail server did not accept it ('.class_basename($e).'). It is tried again when the schedule runs finance:mail:retry, or send the reminder again from the invoice.', 'handled_at' => now()]);
    }

    /** Puts reminders that failed in the last few days back in the queue, once the cause is fixed. @return int how many */
    public function retryFailed(int $days = 3): int
    {
        $count = 0;
        foreach (LedgerContext::owningRowsIn('sales_reminders') as $context) {
            LedgerContext::run($context, function () use ($context, $days, &$count) {
                $rows = SalesReminder::query()->forContext($context)->where('outcome', 'failed')->where('handled_at', '>=', now()->subDays($days))->get();
                foreach ($rows as $row) {
                    $row->forceFill(['outcome' => 'queued'])->save();
                    SendTrackedMail::dispatch('reminder', $row->id, $context->ownerAttributes()['user_id'] ?? null, $context->ownerAttributes()['team_id'] ?? null);
                    $count++;
                }
            });
        }

        return $count;
    }

    /** A signed link that stops reminders to this customer (E-08). */
    public function unsubscribeUrl(Party $party): string
    {
        $owner = $party->ledgerContext()->ownerAttributes();

        return URL::signedRoute('reminders.unsubscribe', ['party' => $party->id, 'u' => $owner['user_id'], 't' => $owner['team_id']]);
    }
}
