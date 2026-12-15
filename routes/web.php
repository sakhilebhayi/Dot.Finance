<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\Auth\EcosystemAuthController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\CashFlowController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ForecastController;
use App\Http\Controllers\InfoDotWorkController;
use App\Http\Controllers\InsightController;
use App\Http\Controllers\LedgerContextController;
use App\Http\Controllers\Privacy\PersonalDataExportController;
use App\Http\Controllers\ReconciliationController;
use App\Http\Controllers\RecurringRuleController;
use App\Http\Controllers\Sales\ReminderUnsubscribeController;
use App\Http\Controllers\SchedulerProbeController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SheetImportController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\TransactionImportController;
use App\Http\Controllers\TransferController;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Http\Middleware\ResolveLedgerContext;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Fortify\Features;
use Laravel\Jetstream\Jetstream;

Route::post('/auth/ecosystem', [EcosystemAuthController::class, 'handle'])
    ->withoutMiddleware(['Illuminate\Foundation\Http\Middleware\PreventRequestForgery', 'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken', 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken'])->middleware('throttle:10,1')->name('ecosystem.auth');

// Links minted before the token moved into a POST body carried it in the URL. They are no longer honoured:
// the visitor is sent to the normal sign-in page and the token in the URL is never read.
Route::get('/auth/ecosystem', [EcosystemAuthController::class, 'legacy']);
// Browsers post Content-Security-Policy violation reports here without a session or a CSRF token; the controller keeps
// only the directive and the blocked host. Throttled because anyone can call it.
Route::post('/csp-report', CspReportController::class)
    ->withoutMiddleware(['Illuminate\Foundation\Http\Middleware\PreventRequestForgery', 'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken', 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken'])
    ->middleware('throttle:30,1')
    ->name('csp.report');

Route::get('/', function () {
    return view('welcome');
});

// EA-6 (O-02): the scheduler and queue liveness probe, read by .github/workflows/scheduler-watchdog.yml. Public and read-only: ages and counts only.
Route::get('/up/scheduler', SchedulerProbeController::class)->middleware('throttle:60,1')->name('up.scheduler');

// EA-5 (E-08): a customer stops payment reminders from the link in the email. Signed, public, throttled; GET asks, POST does it (also what a
// mail client's one-click unsubscribe sends). No sign-in and no CSRF token: the signature is the proof, and it only switches reminders off.
Route::get('/reminders/unsubscribe/{party}', [ReminderUnsubscribeController::class, 'show'])
    ->where('party', '[0-9]+')->middleware(['throttle:20,1'])->name('reminders.unsubscribe');
Route::post('/reminders/unsubscribe/{party}', [ReminderUnsubscribeController::class, 'stop'])
    ->where('party', '[0-9]+')->middleware(['throttle:20,1'])
    ->withoutMiddleware(['Illuminate\Foundation\Http\Middleware\PreventRequestForgery', 'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken', 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken'])
    ->name('reminders.unsubscribe.stop');

// Cookie Policy — Jetstream's termsAndPrivacyPolicy feature covers terms.show/policy.show
// natively (registered at /terms-of-service and /privacy-policy, reading resources/markdown/
// terms.md and policy.md). There's no Jetstream equivalent for a Cookie Policy, so this one is
// wired by hand, following the exact same Markdown-source convention.
Route::get('/cookies', function () {
    return view('cookies', [
        'cookies' => Str::markdown(file_get_contents(Jetstream::localizedMarkdownPath('cookies.md'))),
    ]);
})->name('cookies');

Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
    ResolveLedgerContext::class,
    // R-81: the person's companies follow InfoDot during the session (off unless DOTCONNECT_ENABLED).
    FollowBusinessContext::class,
    EnsureCompanyEntitled::class,
])->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    // Work contract 0.4: the link on an InfoDot process step done here.
    Route::get('/infodot/work/{work}', [InfoDotWorkController::class, 'open'])->whereUuid('work')->name('infodot.work.open');

    // The header search's suggestions (JSON): the open ledger only, by role. Enter still submits the GET form to transactions.index.
    Route::get('/search/suggest', [SearchController::class, 'suggest'])->middleware('throttle:90,1')->name('search.suggest');

    // Which ledger is active: the person's own, or one of their companies. Validated against
    // what they belong to (see LedgerContextManager); the active one is kept in the session.
    Route::post('/ledger/context', [LedgerContextController::class, 'update'])->name('ledger.context.switch');

    // EA-7 (D-02): the person downloads everything held about them. POST only, throttled, built on the spot and never stored.
    Route::post('/profile/my-data', PersonalDataExportController::class)->middleware('throttle:3,60')->name('privacy.export');

    // Finance domain: every route below is bound to a model by id (route
    // model binding) and, for the show/edit/update/destroy actions, gated
    // through the matching Policy so one user can never load, edit, or
    // delete another ledger's accounts/transactions/categories/budgets by
    // guessing/incrementing the id (IDOR). Every model carries the shared
    // ledger scope (personal or company, see LedgerContextScope), so index,
    // store and route-model binding are all confined to the active ledger.
    Route::get('/insights', [InsightController::class, 'index'])->name('insights.index');
    Route::get('/reports/cash-flow', CashFlowController::class)->name('reports.cash-flow');
    Route::get('/forecast', ForecastController::class)->name('forecast.index');

    // Must be registered before the transactions resource route below --
    // otherwise "import" is swallowed by {transaction}'s route-model binding.
    // The upload is staged on the server and identified by a token, so the
    // preview and the final import never trust (or have to re-post) the rows.
    Route::get('/transactions/import', [TransactionImportController::class, 'create'])->name('transactions.import.create');
    Route::post('/transactions/import/upload', [TransactionImportController::class, 'upload'])->name('transactions.import.upload');
    Route::get('/transactions/import/{token}', [TransactionImportController::class, 'preview'])->where('token', '[0-9a-f-]{36}')->name('transactions.import.preview');
    Route::post('/transactions/import', [TransactionImportController::class, 'store'])->name('transactions.import.store');
    // R-81: the same import, reading a sheet from the company's Dot.Sheet workbooks instead of an uploaded file (404 unless Dot Connect is on).
    Route::get('/transactions/import/sheet', [SheetImportController::class, 'create'])->name('transactions.import.sheet');
    Route::post('/transactions/import/sheet', [SheetImportController::class, 'store'])->name('transactions.import.sheet.read');
    Route::get('/transactions/{transaction}/source', [SheetImportController::class, 'open'])->name('transactions.source');

    Route::get('/transfers/create', [TransferController::class, 'create'])->name('transfers.create');
    Route::post('/transfers', [TransferController::class, 'store'])->name('transfers.store');
    Route::get('/reconciliation', [ReconciliationController::class, 'index'])->name('reconciliation.index');

    Route::resource('transactions', TransactionController::class)->except(['show']);
    Route::get('/accounts/{account}/delete', [AccountController::class, 'confirmDelete'])->name('accounts.confirm-delete');
    Route::post('/accounts/{account}/opening-balance', [AccountController::class, 'openingBalance'])->name('accounts.opening-balance');
    Route::resource('accounts', AccountController::class)->only(['index', 'store', 'edit', 'update', 'destroy']);
    Route::resource('categories', CategoryController::class)->only(['index', 'store', 'edit', 'update', 'destroy']);
    Route::resource('budgets', BudgetController::class)->only(['index', 'store', 'edit', 'update', 'destroy']);

    Route::get('/recurring', [RecurringRuleController::class, 'index'])->name('recurring.index');
    Route::get('/recurring/{rule}/edit', [RecurringRuleController::class, 'edit'])->name('recurring.edit');
    Route::put('/recurring/{rule}', [RecurringRuleController::class, 'update'])->name('recurring.update');
    Route::post('/recurring/{rule}/pause', [RecurringRuleController::class, 'pause'])->name('recurring.pause');
    Route::post('/recurring/{rule}/resume', [RecurringRuleController::class, 'resume'])->name('recurring.resume');
    Route::post('/recurring/{rule}/stop', [RecurringRuleController::class, 'stop'])->name('recurring.stop');

    // Read-only on purpose: the audit log has no create, update or delete route.
    Route::get('/audit', [AuditController::class, 'index'])->name('audit.index');

    // --- accounting ---
    require __DIR__.'/accounting.php';
    // --- end accounting ---
});

// --- controls ---
require __DIR__.'/controls.php';
require __DIR__.'/billing_desk.php';
// --- end controls ---

// Public sign-up is closed (accounts are created by InfoDot at first sign-in). Keep the named route so any link or
// invitation email that points at it lands on the login page instead of failing.
if (! Features::enabled(Features::registration())) {
    Route::redirect('/register', '/login')->name('register');
}

// --- intel ---
require __DIR__.'/intel.php';
// --- end intel ---

// --- sales ---
require __DIR__.'/sales.php';
// --- end sales ---

// --- shared ---
require __DIR__.'/shared.php';
// --- end shared ---

// --- bank ---
require __DIR__.'/bank.php';
// --- end bank ---

// --- purchases ---
require __DIR__.'/purchases.php';
// --- end purchases ---

// --- reporting ---
require __DIR__.'/reporting.php';
// --- end reporting ---

// --- planning ---
require __DIR__.'/planning.php';
// --- end planning ---

// --- tax ---
require __DIR__.'/tax.php';
// --- end tax ---

// --- tax ---

// --- end tax ---
