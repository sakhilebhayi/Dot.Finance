<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\ImportSource;
use App\Models\Transaction;
use App\Services\Integrations\Sheet\SheetRefused;
use App\Services\Integrations\Sheet\SheetWorkbooks;
use App\Services\TransactionImporter;
use App\Support\Ledger\LedgerRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * R-81: import a sheet from one of the company's Dot.Sheet workbooks. It joins the ordinary import at its second
 * step: the rows are staged on the server and reviewed on the same preview, and nothing is saved until the person
 * presses Import. Each imported transaction then points back to the workbook, the sheet and the content it came from.
 *
 * None of this exists unless Dot Connect is on and the active ledger is a company's.
 */
class SheetImportController extends Controller
{
    public function __construct(private readonly SheetWorkbooks $sheet, private readonly TransactionImporter $importer) {}

    /** Choose an account and a sheet. */
    public function create(Request $request): View
    {
        $this->authorize('record-entries');
        $context = $this->ledger();
        abort_unless($this->sheet->available($request->user(), $context), 404);

        $search = mb_substr(trim((string) $request->query('search')), 0, 100);
        $workbooks = [];
        $problem = null;

        try {
            $workbooks = $this->sheet->list($request->user(), $context, $search);
        } catch (SheetRefused $e) {
            $problem = $e->getMessage();
        }

        return view('transactions.import.sheet', [
            'accounts' => Account::orderBy('name')->get(),
            'workbooks' => $workbooks,
            'search' => $search,
            'problem' => $problem,
            'company' => $context->label(),
        ]);
    }

    /** Read the chosen sheet, keep it on the server and go to the preview. Nothing is written to the ledger yet. */
    public function store(Request $request): RedirectResponse
    {
        $this->authorize('record-entries');
        $user = $request->user();
        $context = $this->ledger();
        abort_unless($this->sheet->available($user, $context), 404);

        $validated = $request->validate([
            'account_id' => ['required', 'integer', LedgerRule::exists('accounts', $context)->whereNull('deleted_at')],
            'source' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{1,64}:[0-9]{1,12}$/'],
        ], ['source.required' => 'Choose the sheet to read.', 'source.regex' => 'Choose the sheet to read.']);

        [$uuid, $sheet] = explode(':', $validated['source']);

        try {
            $read = $this->sheet->read($user, $context, $uuid, (int) $sheet);
        } catch (SheetRefused $e) {
            return back()->withInput()->withErrors(['source' => $e->getMessage()]);
        }

        $token = $this->importer->stageFrom($user, $context, Account::findOrFail($validated['account_id']), $read['csv'], $read['filename'], $read['source']);

        return redirect()->route('transactions.import.preview', ['token' => $token]);
    }

    /**
     * Open the workbook a transaction was imported from. Dot.Sheet decides, in the person's own name, whether they may
     * open it; the address is only ever one under Dot.Sheet's own.
     */
    public function open(Request $request, Transaction $transaction): RedirectResponse
    {
        $this->authorize('view', $transaction);
        $source = $transaction->import_batch_id !== null ? ImportSource::where('import_batch_id', $transaction->import_batch_id)->first() : null;
        abort_if($source === null, 404);

        try {
            $url = $this->sheet->openUrl($request->user(), $this->ledger(), $source);
        } catch (SheetRefused $e) {
            return back()->withErrors(['source' => $e->getMessage()]);
        }

        return $url !== null
            ? redirect()->away($url)
            : back()->withErrors(['source' => 'Dot.Sheet no longer has that workbook, or it is not yours to open.']);
    }
}
