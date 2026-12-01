<?php

namespace App\Services\GigEscrow;

use App\Models\GigEscrow\GigEscrowOutboxEvent;
use App\Services\Licences\LicenceSignature;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Finance -> InfoDot gig escrow events (R-76 contract): POST config('gig_escrow.events.url') with
 * {event_id, type, gig_ref, amount_cents, key, occurred_at}
 * (payout events: gig_ref null plus payout_ref), signed HMAC-SHA256 over "{timestamp}.{raw body}" with the shared
 * GIG_ESCROW_SECRET_INFODOT, made at SEND time so a retry carries a fresh timestamp. InfoDot is idempotent on event_id.
 *
 * A row is written inside the caller's transaction and delivery is attempted INLINE right after that transaction commits: the
 * host runs essential-only cron by owner order, so the request that made the fact also tries to deliver it. The
 * gig-escrow:flush-outbox command is only the retry path. Rows are never deleted.
 */
final class GigEscrowOutbox
{
    /** Seconds before the next try, by attempts made so far. Capped at the last value. */
    private const BACKOFF = [30, 60, 120, 300, 600, 1800, 3600, 7200, 14400, 21600];

    public const TYPES = ['charge.paid', 'charge.failed', 'release.succeeded', 'release.failed', 'refund.succeeded', 'refund.failed', 'payout.succeeded', 'payout.failed'];

    /**
     * Queue one event and deliver it once the surrounding transaction commits. Idempotent on $dedupeKey. Payout events carry
     * gig_ref null and their payout_ref; the other types carry no payout_ref field.
     */
    public function emit(string $type, ?string $gigRef, ?int $amountCents, ?string $key, string $dedupeKey, ?string $payoutRef = null): GigEscrowOutboxEvent
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('Unknown gig escrow event type.');
        }

        $isPayout = str_starts_with($type, 'payout.');

        if ($isPayout === ($payoutRef === null) || ($isPayout && $gigRef !== null) || (! $isPayout && $gigRef === null)) {
            throw new \InvalidArgumentException('A payout event needs a payout_ref and no gig_ref; every other event needs a gig_ref.');
        }

        $eventId = (string) Str::uuid();
        $payload = ['event_id' => $eventId, 'type' => $type, 'gig_ref' => $gigRef];

        if ($isPayout) {
            $payload['payout_ref'] = $payoutRef;
        }

        $payload += ['amount_cents' => $amountCents, 'key' => $key, 'occurred_at' => now()->utc()->toIso8601String()];

        try {
            // A savepoint, so a lost race on the unique key cannot poison the caller's transaction (PostgreSQL aborts it otherwise).
            $event = DB::transaction(fn () => GigEscrowOutboxEvent::query()->create([
                'event_id' => $eventId, 'dedupe_key' => mb_substr($dedupeKey, 0, 190), 'gig_ref' => $gigRef, 'payout_ref' => $payoutRef, 'type' => $type,
                'payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'status' => GigEscrowOutboxEvent::PENDING, 'next_attempt_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return GigEscrowOutboxEvent::query()->where('dedupe_key', mb_substr($dedupeKey, 0, 190))->firstOrFail();
        }

        $id = (int) $event->id;
        DB::afterCommit(function () use ($id) {
            try {
                $this->deliver($id);
            } catch (Throwable $e) {
                report($e); // never break the request that made the fact; the flush command retries
            }
        });

        return $event;
    }

    public function enabled(): bool
    {
        return filled(config('gig_escrow.events.url')) && filled(config('gig_escrow.infodot_secret'));
    }

    /** Deliver one row now if it is due. Returns the row's status afterwards. Safe to call twice at once: only one wins the claim. */
    public function deliver(int $id): string
    {
        $claimed = GigEscrowOutboxEvent::query()->whereKey($id)->where('status', GigEscrowOutboxEvent::PENDING)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->update(['next_attempt_at' => now()->addSeconds(120)]); // a lease: nobody else sends this row for two minutes

        $event = GigEscrowOutboxEvent::query()->find($id);

        if ($event === null) {
            return 'missing';
        }

        if ($claimed === 0) {
            return $event->status;
        }

        if (! $this->enabled()) {
            $this->failed($event, null, 'events not configured', retry: true);

            return $event->status;
        }

        $body = (string) $event->payload;
        $timestamp = time();

        try {
            $response = Http::timeout(max(1, (int) config('gig_escrow.events.timeout', 8)))->connectTimeout(4)->acceptJson()
                ->withHeaders([
                    'X-InfoDot-Platform' => (string) config('gig_escrow.events.platform', 'dot-finance'),
                    'X-InfoDot-Timestamp' => (string) $timestamp,
                    'X-InfoDot-Signature' => LicenceSignature::sign((string) config('gig_escrow.infodot_secret'), $timestamp, $body),
                ])
                ->withBody($body, 'application/json')
                ->post((string) config('gig_escrow.events.url'));
        } catch (Throwable $e) {
            $this->failed($event, null, 'unreachable ('.class_basename($e).')', retry: true);

            return $event->status;
        }

        $status = $response->status();

        if ($status >= 200 && $status < 300) {
            $event->forceFill(['status' => GigEscrowOutboxEvent::SENT, 'sent_at' => now(), 'attempts' => $event->attempts + 1, 'last_http_status' => $status, 'last_error' => null, 'next_attempt_at' => null])->save();

            return $event->status;
        }

        // 400 and 422: the content is refused and will be refused again. 401, 404, 409, 429 and 5xx may clear (config, deploy, load).
        $this->failed($event, $status, 'InfoDot answered '.$status, retry: ! in_array($status, [400, 422], true));

        return $event->status;
    }

    /** Every pending row that is due, oldest first. @return int how many were attempted */
    public function sweep(int $limit = 100): int
    {
        $ids = GigEscrowOutboxEvent::query()->where('status', GigEscrowOutboxEvent::PENDING)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id')->limit($limit)->pluck('id');

        foreach ($ids as $id) {
            $this->deliver((int) $id);
        }

        return $ids->count();
    }

    /** Put dead and rejected rows back in the queue (a person decided to try again). */
    public function requeue(?string $eventId = null): int
    {
        return GigEscrowOutboxEvent::query()->whereIn('status', [GigEscrowOutboxEvent::DEAD, GigEscrowOutboxEvent::REJECTED])
            ->when($eventId, fn ($q) => $q->where('event_id', $eventId))
            ->update(['status' => GigEscrowOutboxEvent::PENDING, 'attempts' => 0, 'next_attempt_at' => now(), 'last_error' => null]);
    }

    /** @return array<string, int> row counts by status */
    public function counts(): array
    {
        return GigEscrowOutboxEvent::query()->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
    }

    public function backoffFor(int $attempts): int
    {
        return self::BACKOFF[min(max(0, $attempts - 1), count(self::BACKOFF) - 1)];
    }

    private function failed(GigEscrowOutboxEvent $event, ?int $http, string $reason, bool $retry): void
    {
        $attempts = $event->attempts + 1;
        $max = max(1, (int) config('gig_escrow.events.max_attempts', 15));
        $dead = $retry && $attempts >= $max;

        $event->forceFill([
            'attempts' => $attempts, 'last_http_status' => $http, 'last_error' => mb_substr($reason, 0, 200),
            'status' => ! $retry ? GigEscrowOutboxEvent::REJECTED : ($dead ? GigEscrowOutboxEvent::DEAD : GigEscrowOutboxEvent::PENDING),
            'next_attempt_at' => $retry && ! $dead ? now()->addSeconds($this->backoffFor($attempts)) : null,
        ])->save();

        Log::warning('Gig escrow event to InfoDot did not go through.', ['event_id' => $event->event_id, 'type' => $event->type, 'attempts' => $attempts, 'http' => $http, 'outcome' => $event->status]);
    }
}
