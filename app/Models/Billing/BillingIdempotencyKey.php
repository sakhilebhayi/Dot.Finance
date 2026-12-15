<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * The stored answer to one platform write, by the platform's Idempotency-Key. Kept 24 hours (model:prune), then the key may be reused.
 *
 * @property int $id
 * @property int $billing_platform_id
 * @property string $idempotency_key
 * @property string $request_hash
 * @property int|null $response_status
 * @property string|null $response_body
 */
class BillingIdempotencyKey extends Model
{
    use MassPrunable;

    protected $guarded = [];

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDay());
    }
}
