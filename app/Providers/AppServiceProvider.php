<?php

namespace App\Providers;

use App\Database\GuardedMySqlConnection;
use App\Database\GuardedSqliteConnection;
use App\Events\Licences\LicencePaymentRecorded;
use App\Events\Licences\LicenceRefundRecorded;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Jobs\IssueLicenceInvoice;
use App\Listeners\ApplyConnectEvent;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\RecurringRule;
use App\Models\Transaction;
use App\Models\User;
use App\Observers\FinanceAuditObserver;
use App\Services\AccountBalances;
use App\Services\Accounting\Chart;
use App\Services\Accounting\FxRateProvider;
use App\Services\Accounting\FxServiceRateProvider;
use App\Services\Accounting\GlSync;
use App\Services\Billing\BillingOperators;
use App\Services\Paystack\HttpPaystackGateway;
use App\Services\Paystack\PaystackGateway;
use App\Support\EssentialCron;
use App\Support\Ledger\LedgerAccess;
use App\Support\Ledger\LedgerContext;
use App\Support\Ledger\LedgerContextManager;
use App\Support\Ui\Navigation;
use App\Support\Ui\StartHere;
use App\Support\Ui\StateLine;
use Dot\Connect\Events\ConnectEventReceived;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One manager per application: it holds the explicitly named contexts (console, queue)
        // for the duration of their callbacks.
        $this->app->singleton(LedgerContextManager::class);

        // A refused SQLite commit (a deferred key such as the journal balance gate) is rolled back, never left open.
        Connection::resolverFor('sqlite', fn ($connection, $database, $prefix, $config) => new GuardedSqliteConnection($connection, $database, $prefix, $config));
        // MariaDB asks nothing at the moment of saving, so the journal balance rule is asked by the connection itself.
        Connection::resolverFor('mysql', fn ($connection, $database, $prefix, $config) => new GuardedMySqlConnection($connection, $database, $prefix, $config));

        // Derived balances are computed once per request (flushed on every write).
        $this->app->scoped(AccountBalances::class);

        // The accounting layer. The rate provider is an interface; the ONE binding is the fx_rates-backed service (R-44
        // integration, D-1203): no other provider may bind FxRateProvider (a test reads the source to prove it). It posts a
        // foreign-currency row at a rate on record within a week and defers it when there is none; same-currency rows need none.
        $this->app->singleton(FxRateProvider::class, FxServiceRateProvider::class);
        $this->app->scoped(Chart::class);
        $this->app->scoped(GlSync::class);

        // R-53: Paystack sits behind one interface; tests swap in FakePaystackGateway. No key = the feature is off.
        $this->app->singleton(PaystackGateway::class, HttpPaystackGateway::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        EssentialCron::listen();

        // Central billing: Billing API v1 is limited per signing key, so one platform cannot use up another's allowance.
        RateLimiter::for('billing-api', fn (Request $request) => Limit::perMinute((int) config('billing.rate_per_minute', 120))->by('billing:'.$request->header('X-Dot-Key-Id', (string) $request->ip())));

        // R-81: changes to people and companies that InfoDot sends (only when Connect is switched on).
        Event::listen(ConnectEventReceived::class, ApplyConnectEvent::class);

        // R-53: a recorded licence payment or refund becomes an invoice or credit note, off the webhook path.
        Event::listen(LicencePaymentRecorded::class, fn ($e) => IssueLicenceInvoice::dispatch($e->payment->id));
        Event::listen(LicenceRefundRecorded::class, fn ($e) => IssueLicenceInvoice::dispatch($e->payment->id, $e->amountMinor, $e->refundId));

        // R-50: Livewire updates from a page in the signed-in area carry that page's entitlement check with them.
        Livewire::addPersistentMiddleware([EnsureCompanyEntitled::class]);

        // Every id in a URL is a whole number that fits a bigint. Without this, /accounts/abc/edit reaches the database as
        // `id = 'abc'` and PostgreSQL answers 500 (invalid input syntax for type bigint), as does an id of 25 digits; SQLite
        // quietly says "not found". Now both are a plain 404 before any query (QA security D-1418). Tokens (uuid, share) are not here.
        foreach ([
            'account', 'application', 'approval', 'attachment', 'bankMatch', 'bankRule', 'bill', 'budget', 'category', 'claim', 'claimLine', 'detail', 'dimension', 'document', 'draft', 'entry',
            'glAccount', 'insight', 'limit', 'line', 'link', 'member', 'message', 'notification', 'party', 'payment', 'period', 'planBudget', 'policy', 'provisionalPayment', 'purchaseOrder', 'reconciliation', 'stockItem',
            'recurring', 'reportExport', 'reportPreset', 'returnAdjustment', 'rule', 'run', 'scenario', 'statement', 'taxAdjustment', 'taxCorrespondence', 'taxDeadline', 'taxDocument',
            'taxPayrollRun', 'taxReturn', 'template', 'transaction',
        ] as $parameter) {
            Route::pattern($parameter, '[0-9]{1,18}');
        }

        // Every create / update / delete of a ledger record writes an audit row.
        foreach ([Transaction::class, Account::class, Category::class, Budget::class, RecurringRule::class] as $model) {
            $model::observe(FinanceAuditObserver::class);
        }

        // The shell and the pages that word themselves by ledger get the active one as $activeLedger
        // (a LedgerContext, or null when none can be established).
        View::composer(['layouts.app', 'dashboard', 'accounts.*', 'insights.*', 'audit.*'], fn ($view) => $view->with('activeLedger', LedgerContext::current()));

        // The shell: the map of the product, the quick actions and the state line ("what needs you"), computed once
        // per page render for the active ledger. Only the authenticated shell asks for them.
        View::composer('layouts.app', function ($view): void {
            $ledger = LedgerContext::current();
            $person = auth()->user();
            // What needs attention and the first steps are about the books, which an ordinary member never sees.
            $books = $person instanceof User && LedgerAccess::current($person)?->ownClaimsOnly() !== true;
            $view->with([
                'fxNav' => Navigation::resolved(Route::currentRouteName()),
                'fxQuick' => Navigation::quickActions(),
                'fxState' => $books ? StateLine::for($ledger) : [],
                'fxStart' => $books && $ledger ? StartHere::for() : [],
            ]);
        });

        Paginator::defaultView('vendor.pagination.fx');
        Paginator::defaultSimpleView('vendor.pagination.fx-simple');

        // Abilities that act on the active ledger rather than on one record. The model
        // policies cover everything that has a record to point at.
        Gate::define('record-entries', fn (User $user) => LedgerAccess::current($user)?->canRecordEntries() ?? false);
        Gate::define('view-audit', fn (User $user) => LedgerAccess::current($user)?->canViewAudit() ?? false);

        // Central billing 2g: operator rights over ecosystem billing, held only in the seller's own ledger (BillingOperators).
        Gate::define('billing.admin', fn (User $user) => BillingOperators::isAdmin($user));
        Gate::define('billing.refund', fn (User $user) => BillingOperators::mayRefund($user));
    }
}
