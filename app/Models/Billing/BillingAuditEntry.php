<?php

namespace App\Models\Billing;

use App\Models\Builders\AppendOnlyBuilder;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One line of the billing audit chain (central billing 2g). Written only by BillingAudit; append-only in the model, the builder and
 * the database.
 *
 * @property int $id
 * @property int $sequence
 * @property string $action
 * @property string $subject_type
 * @property string $subject_id
 * @property string $actor
 * @property string $details
 * @property string $recorded_at
 * @property string|null $prev_hash
 * @property string $entry_hash
 * @property int $hash_version
 * @property Carbon|null $created_at
 */
class BillingAuditEntry extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'billing_audit';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['sequence' => 'integer', 'hash_version' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The billing audit is append-only: rows cannot be updated.'));
        static::deleting(fn () => throw new LogicException('The billing audit is append-only: rows cannot be deleted.'));
    }

    /** @return AppendOnlyBuilder<*> */
    public function newEloquentBuilder($query): AppendOnlyBuilder
    {
        return new AppendOnlyBuilder($query);
    }

    /** @return array<string, mixed> */
    public function detailsArray(): array
    {
        $decoded = json_decode($this->details, true);

        return is_array($decoded) ? $decoded : [];
    }
}
