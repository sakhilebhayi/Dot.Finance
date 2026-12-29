<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Models\Accounting\GlAccount;
use App\Models\Accounting\LedgerSetting;
use App\Models\Concerns\HasLedgerContext;
use App\Services\AccountBalances;
use App\Support\Ledger\LedgerContext;
use App\Support\Ledger\Turns;
use Closure;
use Database\Factories\AccountFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Account extends Model
{
    /** @use HasFactory<AccountFactory> */
    use HasFactory, HasLedgerContext, SoftDeletes;

    /**
     * There is deliberately no `balance` here. The legacy accounts.balance column
     * is a record of what the user once typed; the balance is derived from the
     * ledger (see scopeWithBalance) and cannot be assigned.
     */
    protected $fillable = [
        'user_id', 'team_id', 'name', 'type', 'currency', 'institution',
        'opening_balance_cents', 'opening_balance_date',
    ];

    protected $casts = [
        'opening_balance_cents' => 'integer',
        'opening_balance_date' => DateOnly::class,
    ];

    protected static function booted(): void
    {
        $flush = static fn () => app(AccountBalances::class)->flush();
        static::saved($flush);
        static::deleted($flush);
        static::restored($flush);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function glAccount(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'gl_account_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class)->latest('date');
    }

    /**
     * Current balance = opening balance + every signed transaction dated on or
     * after the opening date, computed in the database as one correlated
     * subquery per account (a single statement for the whole list).
     *
     * A null opening date means "no lower bound": every transaction counts.
     * Transactions dated before the opening date are history the opening
     * balance already absorbed; they are kept but never reconstructed.
     */
    public function scopeWithBalance(Builder $query): Builder
    {
        $signed = Transaction::signedCentsSql('t');

        if (empty($query->getQuery()->columns)) {
            $query->select('accounts.*');
        }

        return $query->addSelect([
            DB::raw(
                "(accounts.opening_balance_cents + COALESCE((SELECT SUM({$signed}) FROM transactions t"
                .' WHERE t.account_id = accounts.id AND t.deleted_at IS NULL'
                .' AND (accounts.opening_balance_date IS NULL OR t.date >= accounts.opening_balance_date)'
                .'), 0)) AS derived_balance_cents'
            ),
        ]);
    }

    /**
     * The derived balance in cents. Free when the account was loaded through
     * withBalance(); otherwise one query for this account.
     */
    public function balanceCents(): int
    {
        if (array_key_exists('derived_balance_cents', $this->attributes)) {
            return (int) $this->attributes['derived_balance_cents'];
        }

        $fresh = static::query()->forContext($this->ledgerContext())->withBalance()->whereKey($this->getKey())->first();

        return (int) ($fresh?->attributes['derived_balance_cents'] ?? $this->opening_balance_cents);
    }

    /**
     * Whether any transaction, deleted ones included, was ever recorded against
     * this account. Used to lock the currency: a deleted transaction still sits
     * in the audit trail in the account's currency.
     */
    public function hasTransactions(): bool
    {
        return Transaction::query()->forContext($this->ledgerContext())->withTrashed()->where('account_id', $this->id)->exists();
    }

    /**
     * For use inside the transaction that adds entries: the accounts stay as they are until it ends, so nobody deletes one while money is being
     * recorded in it. If one was deleted a moment ago, the person is told.
     *
     * The books are taken first, then the accounts, everywhere: the entry is journalled right after, and two changes that take the same two things
     * in a different order would wait for each other.
     *
     * @throws ValidationException
     */
    public static function holdOpen(LedgerContext $ledger, int ...$ids): void
    {
        $ids = array_unique($ids);
        LedgerSetting::query()->forContext($ledger)->lockForUpdate()->value('id');

        if (count(self::query()->forContext($ledger)->whereKey($ids)->orderBy('id')->lockForUpdate()->pluck('id')->all()) !== count($ids)) {
            throw ValidationException::withMessages(['account_id' => 'That account was deleted a moment ago. Choose another one.']);
        }
    }

    /**
     * Changes or deletes this account while nobody records money in it. The model is brought up to date first.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public function onItsOwn(Closure $change): mixed
    {
        return DB::transaction(function () use ($change) {
            LedgerSetting::query()->forContext($this->ledgerContext())->lockForUpdate()->value('id');

            return Turns::on($this, $change);
        }, 3);
    }
}
