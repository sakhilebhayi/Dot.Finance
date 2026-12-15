<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One event Finance must tell a platform, with a sequence number per account and platform (central billing 2e records, 2f delivers).
 *
 * @property int $id
 * @property string $event_id
 * @property int $billing_platform_id
 * @property int $billing_account_id
 * @property int $sequence
 * @property string $type
 * @property array<string, mixed> $payload
 * @property string $status
 * @property int $attempts
 * @property Carbon|null $next_attempt_at
 * @property Carbon|null $delivered_at
 * @property string|null $last_error
 */
class BillingEventOut extends Model
{
    protected $table = 'billing_events_out';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['payload' => 'array', 'sequence' => 'integer', 'attempts' => 'integer', 'next_attempt_at' => 'datetime', 'delivered_at' => 'datetime'];
    }
}
