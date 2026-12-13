<?php

namespace App\Models\Licences;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One payment Paystack confirmed for a licence batch (R-53), and the tax invoice Finance issued for it.
 *
 * @property int $id
 * @property int|null $licence_batch_id
 * @property string $paystack_reference
 * @property string $kind
 * @property int $amount_minor
 * @property string $currency
 * @property Carbon $paid_at
 * @property Carbon|null $period_start
 * @property Carbon|null $period_end
 * @property string $status
 * @property int $refunded_minor
 * @property string|null $refund_id
 * @property array<int, string>|null $refund_ids
 * @property string|null $invoice_status
 * @property int|null $sales_document_id
 * @property string|null $invoice_error
 * @property-read LicenceBatch|null $batch
 */
class LicencePayment extends Model
{
    protected $table = 'licence_payments';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'refunded_minor' => 'integer', 'refund_ids' => 'array', 'paid_at' => 'datetime', 'period_start' => 'datetime', 'period_end' => 'datetime'];
    }

    /** @return BelongsTo<LicenceBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(LicenceBatch::class, 'licence_batch_id');
    }
}
