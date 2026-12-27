<?php

namespace App\Models\Purchases;

use App\Casts\DateOnly;
use App\Contracts\Approvable;
use App\Enums\Capability;
use App\Models\Concerns\HasLedgerContext;
use App\Models\Concerns\ReportsToInfoDot;
use App\Models\Controls\ApprovalRequest;
use App\Models\Shared\Party;
use App\Models\User;
use App\Services\Purchases\PurchaseLedger;
use App\Services\Purchases\PurchaseOrderWorkflow;
use App\Support\Ledger\LedgerAccess;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A purchase request that becomes a purchase order. One record: draft, awaiting_approval, approved, ordered (numbered, and never edited
 * again), closed, or cancelled. It promises money and never moves any: nothing is posted to the ledger until the supplier's bill is.
 *
 * @property int|null $user_id
 * @property int|null $team_id
 */
class PurchaseOrder extends Model implements Approvable
{
    use HasLedgerContext, ReportsToInfoDot;

    public const STATUSES = ['draft' => 'Draft', 'awaiting_approval' => 'Awaiting approval', 'approved' => 'Approved, not ordered', 'ordered' => 'Ordered', 'closed' => 'Closed', 'cancelled' => 'Cancelled'];

    /** A queued email that has said nothing for this long is taken to be lost, and the order can be sent again. */
    private const SEND_PATIENCE_MINUTES = 30;

    protected $fillable = [
        'user_id', 'team_id', 'title', 'reason', 'needed_by', 'status', 'party_id', 'currency', 'fx_rate_e8', 'tax_inclusive', 'total_cents', 'base_total_cents',
        'created_by', 'submitted_by', 'submitted_at', 'rejection_reason', 'number', 'ordered_on', 'ordered_at', 'ordered_by', 'expected_on', 'delivery_address', 'supplier_note',
        'buyer_snapshot', 'supplier_snapshot', 'sent_to', 'send_requested_at', 'sent_at', 'send_error', 'ended_reason', 'ended_at', 'ended_by', 'client_token', 'version',
    ];

    protected $casts = [
        'needed_by' => DateOnly::class,
        'ordered_on' => DateOnly::class,
        'expected_on' => DateOnly::class,
        'fx_rate_e8' => 'integer',
        'tax_inclusive' => 'boolean',
        'total_cents' => 'integer',
        'base_total_cents' => 'integer',
        'buyer_snapshot' => 'array',
        'supplier_snapshot' => 'array',
        'submitted_at' => 'datetime',
        'ordered_at' => 'datetime',
        'send_requested_at' => 'datetime',
        'sent_at' => 'datetime',
        'ended_at' => 'datetime',
        'version' => 'integer',
    ];

    protected $attributes = ['status' => 'draft', 'version' => 1];

    /** Whether the business can use purchase orders at all (config/purchases.php, off until the owner says so). */
    public static function enabled(): bool
    {
        return (bool) config('purchases.orders.enabled');
    }

    public function ledgerReferences(): array
    {
        return ['party_id' => Party::class];
    }

    /** @return HasMany<PurchaseOrderLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class)->orderBy('line_no');
    }

    /** @return HasMany<PurchaseReceipt, $this> */
    public function receipts(): HasMany
    {
        return $this->hasMany(PurchaseReceipt::class)->orderByDesc('received_on')->orderByDesc('id');
    }

    /** @return HasMany<Bill, $this> */
    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class)->orderByDesc('bill_date')->orderByDesc('id');
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function orderer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by');
    }

    /**
     * The ones $user may open: all of them for someone who reads the books, else only what they asked for (PurchaseOrderPolicy::view).
     *
     * @param  Builder<PurchaseOrder>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->when(! LedgerAccess::allows(Capability::ViewFinance, $user), fn (Builder $q) => $q->where('created_by', $user->id));
    }

    /** It was placed with a supplier, whatever happened to it afterwards. */
    public function wasOrdered(): bool
    {
        return $this->number !== null;
    }

    public function displayNumber(): string
    {
        return $this->number ?? 'Request '.$this->id;
    }

    public function isSending(): bool
    {
        return $this->send_requested_at !== null && $this->sent_at === null && $this->send_error === null
            && $this->send_requested_at->gt(now()->subMinutes(self::SEND_PATIENCE_MINUTES));
    }

    public function isLate(): bool
    {
        return $this->status === 'ordered' && $this->expected_on !== null && $this->expected_on->toDateString() < now()->toDateString();
    }

    // ── Approvable ──────────────────────────────────────────────────────

    public function approvalSubjectKind(): string
    {
        return 'purchase';
    }

    public function approvalAmountCents(): int
    {
        return $this->base_total_cents;
    }

    public function approvalCurrency(): ?string
    {
        return app(PurchaseLedger::class)->baseCurrencyOrDefault($this->ledgerContext());
    }

    /** No typed words: this label goes to InfoDot and into the audit log. */
    public function approvalLabel(): string
    {
        return '#'.$this->id;
    }

    public function onApprovalDecided(ApprovalRequest $request): void
    {
        app(PurchaseOrderWorkflow::class)->approvalDecided($this, $request);
    }

    public function auditLabel(): string
    {
        return ($this->number !== null ? 'Purchase order '.$this->number : 'Purchase request #'.$this->id).' '.Money::format((int) $this->total_cents, $this->currency);
    }
}
