<?php

namespace App\Console\Commands\Licences;

use App\Models\Licences\PaystackWebhookEvent;
use App\Services\Paystack\PaystackWebhookHandler;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Central billing 2a. Replays Paystack events that arrived before the thing they are about (status waiting) and events that failed
 * and were not redelivered (status received with an error), from the encrypted body kept on the row. An event still waiting after
 * the wait period is marked expired and logged for a person. Bodies of finished events are cleared after 30 days. A finished event is
 * never run again. Nothing here talks to Paystack except the verify call a payment already needs.
 */
#[Signature('licences:webhooks {--id=* : Replay only these event ids} {--dry : List what would be replayed, change nothing}')]
#[Description('Replay waiting or failed Paystack webhook events, expire old waiting ones, and clear old stored bodies')]
class ReplayWebhooks extends Command
{
    /** An event younger than this may still be in flight in the request that received it. */
    private const SETTLE_MINUTES = 5;

    private const BODY_DAYS = 30;

    public function handle(PaystackWebhookHandler $handler): int
    {
        $ids = array_map('intval', (array) $this->option('id'));
        $dry = (bool) $this->option('dry');
        $waitDays = (int) config('paystack.webhooks.wait_days', 7);
        $failures = 0;

        $query = PaystackWebhookEvent::query()->whereIn('status', ['waiting', 'received'])->whereNotNull('body')->orderBy('id');
        $ids === [] ? $query->where('updated_at', '<=', now()->subMinutes(self::SETTLE_MINUTES)) : $query->whereIn('id', $ids);

        $query->each(function (PaystackWebhookEvent $row) use ($handler, $dry, $waitDays, &$failures) {
            if ($row->status === 'waiting' && $row->created_at !== null && $row->created_at->lte(now()->subDays($waitDays))) {
                $this->line("#{$row->id} {$row->event_type}: waited {$waitDays} days, expired");
                if (! $dry) {
                    $row->forceFill(['status' => 'expired', 'processed_at' => now()])->save();
                    Log::warning('A Paystack event waited too long for what it is about and was expired; a person should look.', ['event_id' => $row->id, 'event' => $row->event_type]);
                }

                return;
            }

            $body = json_decode((string) $row->body, true);
            if (! is_array($body) || ! is_string($body['event'] ?? null) || ! is_array($body['data'] ?? null)) {
                $this->warn("#{$row->id}: stored body unreadable, skipped");

                return;
            }

            if ($dry) {
                $this->line("#{$row->id} {$row->event_type}: would replay ({$row->status})");

                return;
            }

            try {
                $this->line("#{$row->id} {$row->event_type}: ".$handler->run($row, $body['event'], $body['data']));
            } catch (Throwable $e) {
                $failures++;
                $this->warn("#{$row->id} {$row->event_type}: failed (".class_basename($e).')');
            }
        });

        if (! $dry) {
            PaystackWebhookEvent::query()->whereIn('status', PaystackWebhookEvent::FINISHED)->whereNotNull('body')
                ->where('updated_at', '<=', now()->subDays(self::BODY_DAYS))->update(['body' => null]);
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
