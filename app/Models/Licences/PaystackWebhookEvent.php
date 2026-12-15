<?php

namespace App\Models\Licences;

use Illuminate\Database\Eloquent\Model;

/**
 * One Paystack delivery, recorded once by key. Status: received (in progress, or failed and waiting for Paystack's retry),
 * processed, ignored (verified but not ours), waiting (about something Finance does not know yet: replayed by licences:webhooks),
 * expired (waited too long; a person looks). The body is encrypted at rest and cleared 30 days after the event is finished.
 *
 * @property int $id
 * @property string $event_type
 * @property string $status
 * @property int $attempts
 * @property string|null $body
 * @property \Illuminate\Support\Carbon|null $occurred_at
 * @property \Illuminate\Support\Carbon|null $processed_at
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class PaystackWebhookEvent extends Model
{
    public const FINISHED = ['processed', 'ignored', 'expired'];

    protected $table = 'paystack_webhook_events';

    protected $guarded = [];

    protected $hidden = ['body'];

    protected function casts(): array
    {
        return ['processed_at' => 'datetime', 'occurred_at' => 'datetime', 'body' => 'encrypted'];
    }
}
