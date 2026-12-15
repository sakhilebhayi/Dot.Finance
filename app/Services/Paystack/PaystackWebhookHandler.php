<?php

namespace App\Services\Paystack;

use App\Models\Licences\PaystackWebhookEvent;
use App\Services\Billing\BillingWebhookProcessor;
use App\Services\GigEscrow\GigEscrowWebhookProcessor;
use App\Services\Licences\LicenceWebhookProcessor;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Records a verified Paystack delivery once and runs it, for the webhook and for licences:webhooks (the replay of waiting events).
 * Gig escrow events (R-76) go to GigEscrowWebhookProcessor, central billing events (bil_ references, billing subscriptions and plans)
 * to BillingWebhookProcessor, everything else to the licence processor. The body is kept encrypted so
 * an event that arrived before the thing it is about can be replayed later instead of being lost.
 */
final class PaystackWebhookHandler
{
    public function __construct(private readonly LicenceWebhookProcessor $licences, private readonly GigEscrowWebhookProcessor $gigEscrow, private readonly BillingWebhookProcessor $billing) {}

    /** @param  array<string, mixed>  $data */
    public function record(string $raw, string $type, array $data): PaystackWebhookEvent
    {
        $key = $this->eventKey($type, $data, $raw);

        try {
            return DB::transaction(fn () => PaystackWebhookEvent::query()->firstOrCreate(['event_key' => $key], [
                'event_type' => mb_substr($type, 0, 60), 'reference' => $this->reference($data), 'body_hash' => hash('sha256', $raw),
                'status' => 'received', 'body' => $raw, 'occurred_at' => self::occurredAt($data),
            ]));
        } catch (UniqueConstraintViolationException) {
            return PaystackWebhookEvent::query()->where('event_key', $key)->firstOrFail();
        }
    }

    /**
     * Runs one recorded event and stores the outcome: processed, ignored or waiting. A failure is stored on the row and rethrown, so
     * the caller decides what to answer (the webhook asks Paystack to retry; the replay command reports it).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws PaystackException|Throwable
     */
    public function run(PaystackWebhookEvent $row, string $type, array $data): string
    {
        $row->increment('attempts');

        try {
            $at = $row->occurred_at === null ? null : CarbonImmutable::instance($row->occurred_at);
            $outcome = match (true) {
                $this->gigEscrow->claims($type, $data) => $this->gigEscrow->handle($type, $data),
                $this->billing->claims($type, $data) => $this->billing->handle($type, $data, $at),
                default => $this->licences->handle($type, $data, $at),
            };
        } catch (PaystackException $e) {
            $row->forceFill(['error' => mb_substr('verification: '.$e->getMessage(), 0, 200)])->save();

            throw $e;
        } catch (Throwable $e) {
            $row->forceFill(['error' => mb_substr(class_basename($e).': '.$e->getMessage(), 0, 200)])->save();

            throw $e;
        }

        $status = match ($outcome) {
            LicenceWebhookProcessor::PROCESSED => 'processed',
            LicenceWebhookProcessor::WAITING => 'waiting',
            default => 'ignored',
        };
        $row->forceFill(['status' => $status, 'processed_at' => $status === 'waiting' ? null : now(), 'error' => null])->save();

        return $outcome;
    }

    /**
     * Paystack's own time for the event (when the money moved, else when the thing was made), so a late notice can be told from a
     * current one. Null when the payload carries none: the event is then treated as happening now, as before.
     *
     * @param  array<string, mixed>  $data
     */
    public static function occurredAt(array $data): ?CarbonImmutable
    {
        foreach (['paid_at', 'paidAt', 'transaction.paid_at', 'created_at', 'createdAt'] as $field) {
            $value = data_get($data, $field);

            if (is_string($value) && $value !== '') {
                try {
                    $at = CarbonImmutable::parse($value);

                    // A time in the future is not trusted: it would make every later event look stale.
                    return $at->isAfter(CarbonImmutable::now()->addMinutes(5)) ? null : $at;
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return null;
    }

    /** Paystack events carry no id of their own (UNVERIFIED), so the key is the event type plus the identity of what it is about. @param array<string, mixed> $data */
    private function eventKey(string $type, array $data, string $raw): string
    {
        $identity = match ($type) {
            'invoice.update', 'invoice.create', 'invoice.payment_failed' => ($data['invoice_code'] ?? '').'|'.($data['paid'] ?? '').'|'.($data['status'] ?? '').'|'.($data['transaction']['reference'] ?? ''),
            'subscription.create', 'subscription.disable', 'subscription.not_renew' => ($data['subscription_code'] ?? '').'|'.($data['status'] ?? ''),
            'refund.processed', 'refund.failed', 'refund.pending', 'refund.processing' => ($data['id'] ?? $data['refund_reference'] ?? '').'|'.($data['transaction_reference'] ?? ''),
            default => (string) ($data['reference'] ?? ''),
        };

        return mb_substr($type.':'.($identity !== '' && trim($identity, '|') !== '' ? $identity : 'body-'.hash('sha256', $raw)), 0, 190);
    }

    /** @param  array<string, mixed>  $data */
    private function reference(array $data): ?string
    {
        $ref = $data['reference'] ?? $data['transaction']['reference'] ?? $data['transaction_reference'] ?? null;

        return is_string($ref) ? mb_substr($ref, 0, 120) : null;
    }
}
