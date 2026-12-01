<?php

namespace App\Console\Commands\GigEscrow;

use App\Models\GigEscrow\GigEscrowOutboxEvent;
use App\Services\GigEscrow\GigEscrowOutbox;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The retry path for gig escrow events to InfoDot (R-76). Every event is first tried inline by the request that made it; this
 * sends whatever is still due, and shows what is waiting. Exits non-zero while any row is dead or rejected. Never deletes a row.
 */
#[Signature('gig-escrow:flush-outbox {--status : Only list the rows that are not delivered} {--requeue : Put dead and rejected rows back in the queue} {--event= : Limit --requeue to one event_id}')]
#[Description('Deliver due gig escrow events to InfoDot, list undelivered ones, or requeue failed ones')]
class FlushOutbox extends Command
{
    public function handle(GigEscrowOutbox $outbox): int
    {
        if ($this->option('requeue')) {
            $this->info($outbox->requeue($this->option('event') ?: null).' row(s) put back in the queue.');
        }

        if (! $this->option('status')) {
            $this->line('Attempted '.$outbox->sweep().' due row(s).');
        }

        $open = GigEscrowOutboxEvent::query()->where('status', '<>', GigEscrowOutboxEvent::SENT)->orderBy('id')->get();
        $this->line('Outbox: '.json_encode($outbox->counts() ?: ['empty' => 0]));

        if ($open->isNotEmpty()) {
            $this->table(['event_id', 'type', 'gig_ref', 'status', 'attempts', 'http', 'last error', 'next try'], $open->map(fn ($e) => [
                $e->event_id, $e->type, $e->gig_ref, $e->status, $e->attempts, $e->last_http_status, $e->last_error, $e->next_attempt_at?->toDateTimeString(),
            ])->all());
        }

        return $open->whereIn('status', [GigEscrowOutboxEvent::DEAD, GigEscrowOutboxEvent::REJECTED])->isEmpty() ? self::SUCCESS : self::FAILURE;
    }
}
