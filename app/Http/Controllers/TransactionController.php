<?php

namespace App\Http\Controllers;

use App\Exceptions\Bank\ReconciliationRefused;
use App\Models\Account;
use App\Models\Category;
use App\Models\ImportSource;
use App\Models\RecurringRule;
use App\Models\Transaction;
use App\Rules\MoneyAmount;
use App\Services\Accounting\Exceptions\PeriodClosed;
use App\Services\Accounting\GlSync;
use App\Services\TransactionRecurrenceService;
use App\Support\Ledger\LedgerContext;
use App\Support\Ledger\LedgerRule;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TransactionController extends Controller
{
    public function __construct(private readonly TransactionRecurrenceService $recurrenceService) {}

    /**
     * Display a filterable, searchable list of the active ledger's transactions.
     *
     * No explicit owner filter needed: Transaction's, Account's, and Category's
     * shared ledger scope confines every query to the active context.
     */
    public function index(Request $request)
    {
        $query = Transaction::query()->with(['account', 'category']);

        if ($search = trim((string) $request->query('search'))) {
            $query->where('description', 'like', '%'.$search.'%');
        }

        if ($type = $request->query('type')) {
            $query->where('type', $type);
        }

        if ($categoryId = $request->query('category_id')) {
            if ($categoryId === 'none') {
                // "No category": the state line links here. Transfers carry no category by design, so they are not "uncategorised".
                $query->whereNull('category_id')->whereIn('type', ['income', 'expense']);
            } else {
                $query->where('category_id', $categoryId);
            }
        }

        if ($accountId = $request->query('account_id')) {
            $query->where('account_id', $accountId);
        }

        // Plain range comparisons (dates are stored as bare Y-m-d), so the date index stays usable.
        if ($from = $this->dateOrNull($request->query('from'))) {
            $query->where('date', '>=', $from);
        }

        if ($to = $this->dateOrNull($request->query('to'))) {
            $query->where('date', '<', Carbon::parse($to)->addDay()->toDateString());
        }

        $transactions = $query->latest('date')->latest('id')->paginate(20)->withQueryString();

        $accounts = Account::orderBy('name')->get();
        $categories = Category::orderBy('name')->get();

        return view('transactions.index', compact('transactions', 'accounts', 'categories'));
    }

    /**
     * Show the form for adding a new transaction.
     */
    public function create(Request $request)
    {
        $this->authorize('create', Transaction::class);

        $accounts = Account::orderBy('name')->get();
        $categories = Category::orderBy('name')->get();

        return view('transactions.create', compact('accounts', 'categories'));
    }

    /**
     * Persist a new transaction in the active ledger.
     */
    public function store(Request $request)
    {
        $this->authorize('create', Transaction::class);

        $context = $this->ledger();

        $validated = $this->validateTransaction($request, $context);
        $validated += $context->ownerAttributes();

        // A one-time token from the form: a double click, a retry or a re-submit records the transaction once.
        $token = $request->validate(['client_token' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9\-]+$/']])['client_token'] ?? null;
        if ($token !== null && $token !== '') {
            if (Transaction::query()->where('client_token', $token)->exists()) {
                return redirect()->route('transactions.index')->with('status', 'That transaction was already added; it was not recorded twice.');
            }
            $validated['client_token'] = $token;
        }

        $recurrence = $this->validateRecurrence($request);

        try {
            DB::transaction(function () use ($validated, $recurrence, $context) {
                Account::holdOpen($context, (int) $validated['account_id']);

                // A repeat creates a rule (the editable, pausable schedule) and links
                // this first entry to it. The scheduler writes the later ones.
                if ($recurrence['recurrence_type']) {
                    $start = Carbon::parse($validated['date'])->startOfDay();

                    $rule = RecurringRule::create($context->ownerAttributes() + [
                        'account_id' => $validated['account_id'],
                        'category_id' => $validated['category_id'] ?? null,
                        'description' => $validated['description'],
                        'amount' => $validated['amount'],
                        'type' => $validated['type'],
                        'notes' => $validated['notes'] ?? null,
                        'recurrence_type' => $recurrence['recurrence_type'],
                        'recurrence_interval' => $recurrence['recurrence_interval'],
                        'start_date' => $start,
                        'next_occurrence_date' => $this->recurrenceService->occurrenceAt($start, $recurrence['recurrence_type'], $recurrence['recurrence_interval'], 1),
                    ]);

                    $validated['recurring_rule_id'] = $rule->id;
                }

                $created = Transaction::create($validated);

                // With accounting on, the entry is journalled in this same transaction.
                app(GlSync::class)->transaction($created);
            });
        } catch (PeriodClosed $e) {
            return back()->withErrors(['date' => $e->getMessage().' Record it in an open period, or ask someone who can reopen the period.'])->withInput();
        } catch (UniqueConstraintViolationException) {
            // two copies of the same submit raced: the other one won
            if (isset($validated['client_token']) && Transaction::query()->where('client_token', $validated['client_token'])->exists()) {
                return redirect()->route('transactions.index')->with('status', 'That transaction was already added; it was not recorded twice.');
            }

            throw ValidationException::withMessages(['client_token' => 'That form was already used. Reload the page and try again.']);
        }

        return redirect()->route('transactions.index')->with('status', 'Transaction added.');
    }

    /**
     * Show the form for editing an existing transaction.
     */
    public function edit(Request $request, Transaction $transaction)
    {
        $this->authorize('update', $transaction);

        if ($transaction->isTransfer()) {
            return $this->transferLocked();
        }

        $accounts = Account::orderBy('name')->get();
        $categories = Category::orderBy('name')->get();

        // Keep a since-deleted category selectable so saving does not strip it.
        if ($transaction->category?->trashed()) {
            $categories->push($transaction->category);
        }

        $source = $transaction->import_batch_id !== null ? ImportSource::where('import_batch_id', $transaction->import_batch_id)->first() : null;

        return view('transactions.edit', compact('transaction', 'accounts', 'categories', 'source'));
    }

    /**
     * Update an existing transaction in the active ledger.
     */
    public function update(Request $request, Transaction $transaction)
    {
        $this->authorize('update', $transaction);

        if ($transaction->isTransfer()) {
            return $this->transferLocked();
        }

        $validated = $this->validateTransaction($request, $this->ledger(), $transaction);

        // A transaction's currency is its account's currency. Re-pointing it at an
        // account in another currency would silently turn "100 ZAR" into "100 USD".
        if (Account::findOrFail($validated['account_id'])->currency !== $transaction->currency) {
            return back()->withErrors(['account_id' => "This transaction is in {$transaction->currency}. Pick an account in the same currency, or delete it and enter it again."])->withInput();
        }

        $request->validate(['version' => ['nullable', 'integer', 'min:1']]);

        try {
            DB::transaction(function () use ($request, $transaction, $validated) {
                // Re-read under a row lock and compare the version the form was opened at: someone else
                // saving in between makes this a clear refusal instead of a silent overwrite.
                $locked = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);

                if ($request->filled('version') && (int) $request->input('version') !== (int) $locked->version) {
                    throw ValidationException::withMessages(['version' => 'This transaction was changed by someone else while you were editing it. Reload it and try again.']);
                }

                $locked->update($validated);
                $locked->unsetRelation('account');

                app(GlSync::class)->transaction($locked);
            });
        } catch (PeriodClosed $e) {
            return back()->withErrors(['date' => $e->getMessage().' This entry sits in a closed period, so it cannot be changed. Record an adjustment in an open period instead.'])->withInput();
        } catch (ReconciliationRefused $e) {
            return back()->withErrors(['transaction' => $e->getMessage()])->withInput();
        }

        return redirect()->route('transactions.index')->with('status', 'Transaction updated.');
    }

    /**
     * Delete a transaction in the active ledger.
     */
    public function destroy(Transaction $transaction)
    {
        $this->authorize('delete', $transaction);

        $isTransfer = $transaction->isLinkedTransferLeg();

        try {
            DB::transaction(function () use ($transaction) {
                // Deleting is atomic with its cascade (both legs of a transfer) and with the reversing journal entry.
                $transaction->delete();

                $transaction->transfer_group !== null
                    ? app(GlSync::class)->transferGroup($transaction->ledgerContext(), $transaction->transfer_group)
                    : app(GlSync::class)->transaction($transaction);
            });
        } catch (PeriodClosed $e) {
            return back()->withErrors(['transaction' => $e->getMessage().' It sits in a closed period, so it cannot be deleted. Record an adjustment in an open period instead.']);
        } catch (ReconciliationRefused $e) {
            return back()->withErrors(['transaction' => $e->getMessage()]);
        }

        return redirect()->route('transactions.index')->with('status', $isTransfer ? 'Transfer deleted (both legs).' : 'Transaction deleted.');
    }

    /**
     * Shared validation rules for storing/updating a transaction.
     *
     * account_id/category_id are constrained to rows in the active ledger so nobody
     * can attach a transaction to another person's or another company's account or
     * category by tampering with the submitted id.
     */
    protected function validateTransaction(Request $request, LedgerContext $context, ?Transaction $existing = null): array
    {
        $validated = $request->validate([
            'account_id' => ['required', 'integer', LedgerRule::exists('accounts', $context)->whereNull('deleted_at')],
            'category_id' => ['nullable', 'integer', function (string $attribute, mixed $value, \Closure $fail) use ($existing) {
                // Re-saving a transaction whose category was deleted since must not
                // silently strip it, so the unchanged id is always accepted.
                if ($existing !== null && (int) $value === (int) $existing->category_id) {
                    return;
                }

                if (! Category::whereKey($value)->exists()) {
                    $fail('The selected category is invalid.');
                }
            }],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', new MoneyAmount],
            // Transfers have two legs and their own form (see TransferController).
            'type' => ['required', Rule::in(['income', 'expense'])],
            'date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        // The category's type must match the transaction's, on create and on update.
        if (! empty($validated['category_id'])) {
            $category = Category::withTrashed()->find($validated['category_id']);

            if ($category !== null && $category->type !== $validated['type']) {
                throw ValidationException::withMessages([
                    'category_id' => "\"{$category->name}\" is an {$category->type} category, so it cannot be used on an {$validated['type']}.",
                ]);
            }
        }

        return $validated;
    }

    /** A YYYY-MM-DD string or null; anything else is ignored rather than passed to the query. */
    private function dateOrNull(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)) ? $value : null;
    }

    private function transferLocked()
    {
        return redirect()->route('transactions.index')
            ->with('status', 'A transfer is two linked entries and cannot be edited. Delete it and record it again.');
    }

    /**
     * Recurrence is only settable at creation time (see edit.blade.php,
     * which deliberately doesn't expose these fields) -- update() never
     * calls this, so an edit can never silently wipe an existing anchor's
     * recurrence_type/next_occurrence_date by omitting them from the form.
     */
    protected function validateRecurrence(Request $request): array
    {
        // A field genuinely absent from the request (as opposed to present
        // but empty) is simply omitted from validate()'s return value, not
        // set to null -- these fields are entirely optional on the create
        // form, so both keys are defaulted explicitly rather than trusted
        // to exist.
        $validated = $request->validate([
            'recurrence_type' => ['nullable', Rule::in(['daily', 'weekly', 'monthly', 'yearly'])],
            'recurrence_interval' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        return [
            'recurrence_type' => $validated['recurrence_type'] ?? null,
            'recurrence_interval' => $validated['recurrence_interval'] ?? 1,
        ];
    }
}
