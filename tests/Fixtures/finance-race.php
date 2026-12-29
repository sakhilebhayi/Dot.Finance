<?php

/*
 * Six people act at the same moment. Everybody gets an answer in plain words, nothing happens twice and nothing is lost.
 * The test suite cannot show this: it has one connection. It commits rows: never for a real database.
 */

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Enums\FinanceRole;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\TransactionController;
use App\Models\Account;
use App\Models\Accounting\AccountingPeriod;
use App\Models\Accounting\GlAccount;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingPayment;
use App\Models\Billing\BillingPlatform;
use App\Models\Billing\BillingPrice;
use App\Models\Billing\BillingProduct;
use App\Models\Billing\BillingRefund;
use App\Models\Billing\BillingSubscription;
use App\Models\Category;
use App\Models\Controls\ApprovalRequest;
use App\Models\Planning\PlanBudget;
use App\Models\Purchases\Bill;
use App\Models\Purchases\PurchaseOrder;
use App\Models\Purchases\RecurringBill;
use App\Models\Purchases\StockItem;
use App\Models\Sales\SalesDocument;
use App\Models\Sales\SalesRecurringTemplate;
use App\Models\Shared\Attachment;
use App\Models\Tax\TaxReturn;
use App\Models\Team;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\ChartTemplates;
use App\Services\Accounting\GlBackfill;
use App\Services\Accounting\GlSync;
use App\Services\Accounting\GlVerifier;
use App\Services\Accounting\Periods;
use App\Services\Billing\BillingAccounts;
use App\Services\Billing\BillingAudit;
use App\Services\Billing\BillingCancellation;
use App\Services\Billing\BillingEvents;
use App\Services\Billing\BillingInvoices;
use App\Services\Billing\BillingRefunds;
use App\Services\Billing\BillingWebhookProcessor;
use App\Services\Billing\PriceBook;
use App\Services\Controls\ApprovalPolicies;
use App\Services\Controls\ApprovalPresets;
use App\Services\Controls\ApprovalService;
use App\Services\Controls\LedgerRoles;
use App\Services\Controls\SpendLimits;
use App\Services\Paystack\PaystackGateway;
use App\Services\Planning\PlanBudgets;
use App\Services\Purchases\BillWorkflow;
use App\Services\Purchases\PurchaseOrderWorkflow;
use App\Services\Purchases\PurchaseReceiving;
use App\Services\Purchases\ReceiptCapture;
use App\Services\Purchases\RecurringBills;
use App\Services\Purchases\StockKeeping;
use App\Services\Purchases\SupplierPayments;
use App\Services\Sales\DocumentIssuer;
use App\Services\Sales\DocumentLifecycle;
use App\Services\Sales\ReceiptService;
use App\Services\Sales\RecurringInvoices;
use App\Services\Sales\SalesProfiles;
use App\Services\Sales\WriteOffs;
use App\Services\Shared\Numbering;
use App\Services\Tax\DeadlineGenerator;
use App\Services\Tax\IncomeTaxEstimator;
use App\Services\Tax\IncomeTaxProvision;
use App\Services\Tax\PayrollImport;
use App\Services\Tax\PayrollRuns;
use App\Services\Tax\ProvisionalTaxPlanner;
use App\Services\Tax\TaxProfiles;
use App\Services\Tax\TaxReturnService;
use App\Services\TransferService;
use App\Support\Ledger\LedgerContext;
use Carbon\CarbonImmutable;
use Database\Seeders\TaxHolidaysSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\Process;
use Tests\Concerns\BuildsPurchases;
use Tests\Concerns\BuildsSales;
use Tests\Concerns\BuildsTaxFixtures;
use Tests\Support\FakePaystackGateway;
use Tests\Support\MakesPdfs;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
restore_exception_handler(); // so that a fault ends the script with an error, not with success
app()->isProduction() && exit('never in production');

config(['mail.default' => 'array', 'queue.default' => 'null', 'filesystems.disks.local.root' => sys_get_temp_dir().'/finance-race', 'paystack.secret_key' => 'sk_test_fake_key_for_tests']);
Notification::fake();
Http::preventStrayRequests();
$pay = new FakePaystackGateway;
app()->instance(PaystackGateway::class, $pay);

if (isset($argv[1])) {
    $n = (int) $argv[2];
    $id = json_decode($argv[4], true);
    // Everything a page has read before the button is pressed is read before the moment, as it would be.
    $me = User::find($id['people'][$n] ?? $id['me'] ?? 0);
    $me && Auth::setUser($me);
    $ctx = isset($id['team']) ? LedgerContext::company((int) $id['team']) : null;
    $of = fn (string $model, string $key = 'one') => $model::query()->withoutGlobalScopes()->findOrFail(is_array($id[$key]) ? $id[$key][$n] : $id[$key]);
    $form = function (string $controller, string $method, array $models, array $fields) use ($me): Closure {
        $request = Request::create('/', 'POST', $fields);
        $request->setUserResolver(fn () => $me);
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);

        return function () use ($controller, $method, $request, $models): void {
            app()->call([app($controller), $method], ['request' => $request] + $models);
            if ($errors = app('session.store')->get('errors')) {
                throw ValidationException::withMessages($errors->getBag('default')->toArray());
            }
        };
    };
    $day = fn (string $date) => CarbonImmutable::parse($date);
    $make = fn (): Closure => match ($argv[1]) {
        'person' => fn () => app(ProvisionUserFromInfoDot::class)->create($id['email'], 'New Person', $id['uuid']),
        'company' => fn () => app(SyncTeamsFromInfoDot::class)($me, ['teams' => [['uuid' => $id['uuid'], 'name' => 'New company', 'role' => 'admin']], 'active_team_uuid' => $id['uuid']]),
        'entry' => $form(TransactionController::class, 'store', [], ['account_id' => $id['one'], 'description' => 'Coffee', 'amount' => '10.00', 'type' => 'expense', 'date' => '2026-11-10', 'client_token' => $id['token'] ?? null]),
        'gone' => (fn ($account, $other) => $n === 0
            ? $form(AccountController::class, 'destroy', ['account' => $account], ['confirm_name' => $account->name, 'confirm' => $account->name])
            : ($n % 2 ? $form(TransactionController::class, 'store', [], ['account_id' => $account->id, 'description' => 'Late', 'amount' => '10.00', 'type' => 'expense', 'date' => '2026-11-10'])
                : fn () => app(TransferService::class)->create($me, $other, $account, 500, null, Carbon::parse('2026-11-10'), 'Move', null)))($of(Account::class), $of(Account::class, 'other')),
        'currency' => (fn ($account) => $n === 0
            ? $form(AccountController::class, 'update', ['account' => $account], ['name' => $account->name, 'type' => $account->type, 'currency' => 'USD'])
            : $form(TransactionController::class, 'store', [], ['account_id' => $account->id, 'description' => 'Late', 'amount' => '10.00', 'type' => 'expense', 'date' => '2026-11-10']))($of(Account::class)),
        'budget' => $form(BudgetController::class, 'store', [], ['category_id' => $id['one'], 'amount' => '100.00', 'currency' => 'ZAR', 'month' => 11, 'year' => 2026]),
        'close' => (fn ($period) => $n === 0 ? fn () => app(Periods::class)->close($ctx, $period, $me) : $form(TransactionController::class, 'store', [], ['account_id' => $id['account'], 'description' => 'Late', 'amount' => '10.00', 'type' => 'expense', 'date' => '2026-11-10']))($of(AccountingPeriod::class)),
        'prepare' => fn () => app(GlBackfill::class)->prepare($ctx, 'ZAR', 1, ChartTemplates::COMPANY),
        'bill' => (fn ($bill) => fn () => app(BillWorkflow::class)->submit($me, $bill))($of(Bill::class)),
        'paybill' => fn () => app(SupplierPayments::class)->pay($ctx, $me, ['party_id' => $id['party'], 'cash_account_id' => $id['account'], 'amount_cents' => 115_000, 'paid_on' => '2026-11-10', 'idempotency_key' => 'race-'.$id['one'].'-'.$n, 'allocations' => [['type' => 'bill', 'id' => $id['one'], 'amount_cents' => 115_000]]]),
        'receipt' => (fn ($file) => fn () => app(ReceiptCapture::class)->toBill($ctx, $me, $file, ['party_id' => $id['party'], 'reference' => 'R-'.$id['one'], 'bill_date' => '2026-11-02', 'document_type' => 'tax_invoice', 'gl_account_id' => $id['gl'], 'tax_code' => 'ZA_VAT_STD', 'total_cents' => 115_000]))($of(Attachment::class)),
        'bills' => fn () => app(RecurringBills::class)->generateDue($ctx),
        'take' => (fn ($item) => fn () => app(StockKeeping::class)->move($me, $item, ['kind' => 'used', 'quantity' => '1', 'happened_on' => '2026-11-10']))($of(StockItem::class)),
        'place' => (fn ($order) => fn () => app(PurchaseOrderWorkflow::class)->place($me, $order, []))($of(PurchaseOrder::class)),
        'arrive' => (fn ($order) => fn () => app(PurchaseReceiving::class)->record($me, $order, ['received_on' => '2026-11-10', 'quantities' => [$id['line'] => '4']]))($of(PurchaseOrder::class)),
        'number' => fn () => DB::transaction(fn () => app(Numbering::class)->issue($id['kind'], null, $ctx)),
        'business' => fn () => app(SalesProfiles::class)->save($ctx, ['legal_name' => 'Race (Pty) Ltd', 'vat_registered' => false, 'default_terms_days' => 10 + $n], $me->id),
        'issue' => (fn ($draft) => fn () => app(DocumentIssuer::class)->issue($draft, $me))($of(SalesDocument::class)),
        'receive' => fn () => app(ReceiptService::class)->receive($ctx, $me, ['party_id' => $id['party'], 'cash_account_id' => $id['account'], 'amount_cents' => 100_000, 'paid_on' => '2026-11-10', 'idempotency_key' => 'race-'.$id['one'].'-'.$n, 'allocations' => [['document_id' => $id['one'], 'amount_cents' => 100_000]]]),
        'void' => (fn ($invoice) => fn () => app(DocumentLifecycle::class)->void($invoice, 'Raised twice', $me))($of(SalesDocument::class)),
        'writeoff' => (fn ($invoice) => fn () => app(WriteOffs::class)->request($invoice, 100_000, 'Customer closed down', $me))($of(SalesDocument::class)),
        'invoices' => fn () => app(RecurringInvoices::class)->runFor($ctx),
        'decide' => (fn ($request) => fn () => $n % 2 ? app(ApprovalService::class)->approve($me, $request) : app(ApprovalService::class)->reject($me, $request, 'Not now'))($of(ApprovalRequest::class)),
        'role' => (fn ($member) => fn () => app(LedgerRoles::class)->assign($me, $ctx, $member, FinanceRole::Viewer))($of(User::class)),
        'limit' => fn () => app(SpendLimits::class)->set($me, $ctx, null, FinanceRole::Bookkeeper, 'ZAR', 'monthly', 100_000 + $n),
        'preset' => fn () => app(ApprovalPolicies::class)->applyPreset($me, $ctx, $id['preset']),
        'plan' => (fn ($plan) => fn () => $n === 0 ? app(PlanBudgets::class)->submit($plan, $me) : app(PlanBudgets::class)->setLines($plan, [['gl_account_id' => $id['gl'], 'annual' => 1_000 * ($n + 1)]]))($of(PlanBudget::class)),
        'profile' => fn () => app(TaxProfiles::class)->save($ctx, ['jurisdiction' => 'ZA', 'legal_entity' => 'company', 'tax_regime' => 'standard', 'vat_registered' => true, 'vat_number' => '4123456789', 'vat_category' => 'B', 'vat_basis' => 'invoice', 'vat_registered_on' => '2024-01-01', 'financial_year_end_month' => 2, 'provisional_taxpayer' => true, 'accounting_basis' => 'accrual', 'employs_staff' => true], $me),
        'deadlines' => (fn ($profile) => fn () => app(DeadlineGenerator::class)->generate($ctx, $profile))(app(TaxProfiles::class)->forLedger($ctx)),
        'return' => (fn ($profile) => fn () => app(TaxReturnService::class)->start($ctx, 'vat201', $day('2026-09-01'), $day('2026-10-31'), 'Sep to Oct 2026', $profile, $me))(app(TaxProfiles::class)->forLedger($ctx)),
        'adjust' => (fn ($return, $profile) => fn () => $n === 0 ? app(TaxReturnService::class)->prepare($ctx, $return, $profile, $me) : app(TaxReturnService::class)->addAdjustment($ctx, $return, '18', 'other', 100, 'Found a late invoice', $me))($of(TaxReturn::class), app(TaxProfiles::class)->forLedger($ctx)),
        'submitted' => (fn ($return) => fn () => app(TaxReturnService::class)->recordSubmission($ctx, $return, 'REF-'.$n, $day('2026-11-05'), $me))($of(TaxReturn::class)),
        'revise' => (fn ($return) => fn () => app(TaxReturnService::class)->startRevision($ctx, $return, $me))($of(TaxReturn::class)),
        'settle' => (fn ($return) => fn () => app(TaxReturnService::class)->postSettlement($ctx, $return, $me))($of(TaxReturn::class)),
        'provision' => (fn ($estimate, $gl) => fn () => app(IncomeTaxProvision::class)->post($ctx, $estimate, $gl, $me, $day('2026-11-10')))(app(IncomeTaxEstimator::class)->estimate($ctx, app(TaxProfiles::class)->forLedger($ctx), $day('2027-02-28')), $of(GlAccount::class, 'gl')),
        'provisional' => (fn ($profile) => fn () => app(ProvisionalTaxPlanner::class)->saveEstimate($ctx, $profile, $day('2027-02-28'), 1, 10_000_000 + $n, null, null, $me))(app(TaxProfiles::class)->forLedger($ctx)),
        'payroll' => fn () => app(PayrollRuns::class)->capture($ctx, $day('2026-08-01'), ['gross_pay_cents' => 100_000, 'paye_cents' => 10_000, 'uif_employee_cents' => 1_000, 'uif_employer_cents' => 1_000, 'sdl_cents' => 1_000, 'eti_claimed_cents' => 0, 'employee_count' => $n + 1], $me),
        'import' => fn () => app(PayrollImport::class)->import(['schema' => PayrollImport::SCHEMA, 'hr_run_id' => 'HR-2026-10', 'company_uuid' => $id['uuid'], 'period' => '2026-10', 'currency' => 'ZAR', 'issued_at' => now()->toIso8601String(), 'totals' => ['gross_pay_cents' => 100_000, 'paye_cents' => 10_000, 'uif_employee_cents' => 1_000, 'uif_employer_cents' => 1_000, 'sdl_cents' => 1_000, 'eti_claimed_cents' => 0, 'employee_count' => 1]]),
        'audit' => fn () => DB::transaction(fn () => app(BillingAudit::class)->record('race.tested', 'thing', (string) $n, 'system')),
        'event' => fn () => app(BillingEvents::class)->record($id['platform'], $id['one'], 'race.tested', ['n' => $n]),
        'account' => (fn ($platform) => fn () => app(BillingAccounts::class)->findOrCreate($platform, ['company_uuid' => $id['uuid'], 'name' => 'Acme Mining', 'billing_email' => 'accounts@acme.test']))($of(BillingPlatform::class, 'platform')),
        'product' => (fn ($platform) => fn () => app(PriceBook::class)->register($platform, $id['code'], 'New product', 'allocation', 'machine'))($of(BillingPlatform::class, 'platform')),
        'price' => (fn ($price) => fn () => app(PriceBook::class)->approve($price, 'Owner'))($of(BillingPrice::class)),
        'askback' => (fn ($platform) => fn () => app(BillingRefunds::class)->request($platform, $id['reference'], 100_000, 'Paid twice'))($of(BillingPlatform::class, 'platform')),
        'payback' => (fn ($refund) => fn () => $n % 2 ? app(BillingRefunds::class)->approve($refund, $me) : app(BillingRefunds::class)->reject($refund, $me, 'Outside the window'))($of(BillingRefund::class)),
        'paid' => function () use ($pay, $id): Closure {
            $pay->pay($id['reference'], ['plan_code' => 'PLN_race', 'amount_minor' => 300_000]);

            return fn () => app(BillingWebhookProcessor::class)->handle('charge.success', ['reference' => $id['reference']]);
        },
        'stop' => function () use ($pay, $id, $n, $of): Closure {
            $pay->pay($id['reference'], ['plan_code' => 'PLN_race', 'amount_minor' => 300_000]);
            $subscription = $of(BillingSubscription::class);

            return fn () => $n % 2 ? app(BillingCancellation::class)->cancel($subscription, 'platform:race') : app(BillingWebhookProcessor::class)->handle('charge.success', ['reference' => $id['reference']]);
        },
    };
    $within = fn (Closure $do) => $ctx === null ? $do() : LedgerContext::run($ctx, $do);
    $ready = $within($make);
    if (in_array($argv[1], ['paid', 'stop'], true)) {
        $ready = $ready();
    }
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    try {
        $within($ready);
        echo 'fine';
    } catch (Throwable $e) {
        $ours = $e instanceof ValidationException || $e instanceof HttpExceptionInterface || $e instanceof DomainException || $e instanceof InvalidArgumentException || str_starts_with($e::class, 'App\\');
        $ours || throw $e;
        getenv('WHY') && fwrite(STDERR, $argv[1].': '.$e->getMessage()."\n");
        echo 'refused';
    }
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, array $ids): array
{
    $start = sprintf('%.4F', microtime(true) + 1.3);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $n, $start, json_encode($ids)],
        env: ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'null', 'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null'], timeout: 90), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());
    getenv('WHY') && fwrite(STDERR, implode('', array_map(fn (Process $p) => $p->getErrorOutput(), $all)));
    $said = array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() && in_array($p->getOutput(), ['fine', 'refused'], true) ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr($p->getErrorOutput().$p->getOutput(), 0, 300))), $all));
    ksort($said);

    return $said;
}

abstract class RaceSetUp extends Assert
{
    protected function seed(string $class): void
    {
        DB::table('tax_rules')->exists() && DB::table((new $class) instanceof TaxHolidaysSeeder ? 'tax_holidays' : 'tax_rules')->exists() && ($GLOBALS['seeded'][$class] ?? false) || app($class)->run();
        $GLOBALS['seeded'][$class] = true;
    }

    public function __get(string $name): mixed
    {
        return $this->{$name};
    }

    public function __call(string $name, array $arguments): mixed
    {
        return $this->{$name}(...$arguments);
    }
}

$bad = 0;
$part = getenv('PART') ?: null; // people, sales, books or billing; all of them when none is named
$skip = fn (string $name): bool => $part !== null && $part !== $name;
/** @param int|null $fine how many should have been told yes; null when either answer is right */
$say = function (string $what, int $round, bool $ok, array $said, string $found, ?int $fine) use (&$bad): void {
    $ok = $ok && array_diff_key($said, ['fine' => 1, 'refused' => 1]) === [] && ($fine === null || ($said['fine'] ?? 0) === $fine);
    $bad += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', "round {$round}, {$what}: {$found}; ", json_encode($said), "\n";
};
$count = fn (string $table, array $where): int => DB::table($table)->where($where)->count();

for ($round = 1; $round <= (int) (getenv('ROUNDS') ?: 3); $round++) {
    $people = User::factory()->count(6)->withPersonalTeam()->create();

    if (! $skip('people')) {
        // ── people and their accounts ──────────────────────────────────────
        $said = six('person', ['uuid' => (string) Str::uuid(), 'email' => $email = 'race-'.Str::uuid().'@example.test']);
        $found = $count('users', ['email' => $email]);
        $say('one new person signs in on six screens', $round, $found === 1, $said, "{$found} account", 6);

        $said = six('company', ['people' => $people->pluck('id')->all(), 'uuid' => $new = (string) Str::uuid()]);
        $found = $count('teams', ['infodot_team_uuid' => $new]);
        $members = DB::table('teams')->where('infodot_team_uuid', $new)->value('id');
        $say('one new company arrives with six people', $round, $found === 1, $said, "{$found} company, {$count('team_user', ['team_id' => $members])} members", 6);

        // ── buying ─────────────────────────────────────────────────────────
        $shop = new class('shop') extends RaceSetUp
        {
            use BuildsPurchases;
        };
        $shop->setUpPurchases();
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        $ctx = $shop->ctx;
        $here = ['team' => $shop->company->id, 'me' => $shop->owner->id, 'account' => $shop->bank->id, 'party' => $shop->supplier->id, 'gl' => $shop->gl('6190')->id];
        $in = fn (Closure $do) => LedgerContext::run($ctx, $do);

        $said = six('entry', ['one' => $shop->bank->id, 'token' => $token = (string) Str::uuid()] + $here);
        $found = $count('transactions', ['client_token' => $token]);
        $say('one form sent six times', $round, $found === 1, $said, "{$found} entry", 6);

        $said = six('entry', ['one' => $shop->bank->id] + $here);
        $numbers = DB::table('journal_entries')->where('team_id', $shop->company->id)->orderBy('entry_number')->pluck('entry_number')->all();
        $say('six entries at once', $round, $numbers === range(1, count($numbers)), $said, count($numbers).' journal entries, numbered without a gap: '.($numbers === range(1, count($numbers)) ? 'yes' : 'no'), 6);

        $account = Account::factory()->forCompany($shop->company)->create(['currency' => 'ZAR', 'opening_balance_cents' => 0]);
        $said = six('gone', ['one' => $account->id, 'other' => $shop->bank->id] + $here);
        $left = DB::table('transactions')->where('account_id', $account->id)->whereNull('deleted_at')->count();
        $deleted = DB::table('accounts')->where('id', $account->id)->whereNull('deleted_at')->doesntExist();
        $say('an account deleted while money is recorded in it', $round, ! $deleted || $left === 0, $said, ($deleted ? 'deleted' : 'kept').", {$left} live entries in it", null);

        $account = Account::factory()->forCompany($shop->company)->create(['currency' => 'ZAR', 'opening_balance_cents' => 0]);
        $said = six('currency', ['one' => $account->id] + $here);
        $kinds = DB::table('transactions')->where('account_id', $account->id)->distinct()->pluck('currency')->all();
        $is = DB::table('accounts')->where('id', $account->id)->value('currency');
        $say('an account changes currency while money is recorded in it', $round, $kinds === [$is], $said, "the account is in {$is}, its entries in ".implode(' and ', $kinds), null);
        // Entries in dollars rightly wait for an exchange rate before they reach the books, so the books are checked without them.
        $in(fn () => Transaction::query()->where('account_id', $account->id)->where('currency', 'USD')->get()->each(function (Transaction $t): void {
            $t->delete();
            app(GlSync::class)->transaction($t);
        }));

        $category = Category::factory()->forCompany($shop->company)->create(['type' => 'expense']);
        $said = six('budget', ['one' => $category->id] + $here);
        $found = $count('budgets', ['category_id' => $category->id]);
        $say('one budget added six times', $round, $found === 1, $said, "{$found} budget", 1);

        $bill = $shop->draftBill();
        $said = six('bill', ['one' => $bill->id] + $here);
        $found = $count('journal_entries', ['team_id' => $shop->company->id, 'source_type' => 'bill', 'source_id' => (string) $bill->id]);
        $say('one bill sent to the books six times', $round, $found === 1, $said, "{$found} journal entry", null);

        $said = six('paybill', ['one' => $bill->id] + $here);
        $found = $count('payments', ['team_id' => $shop->company->id, 'status' => 'recorded']);
        $say('one bill paid by six', $round, $found === 1, $said, "{$found} payment", 1);

        Storage::disk('local')->makeDirectory('.');
        $path = tempnam(sys_get_temp_dir(), 'fx');
        file_put_contents($path, MakesPdfs::text(MakesPdfs::invoiceLines('INV-'.random_int(1000, 999_999))));
        $file = app(ReceiptCapture::class)->capture($ctx, $shop->owner, new UploadedFile($path, 'invoice.pdf', null, null, true));
        $said = six('receipt', ['one' => $file->id] + $here);
        $found = $count('bills', ['team_id' => $shop->company->id, 'supplier_reference' => 'R-'.$file->id]);
        $say('one receipt turned into a bill by six', $round, $found === 1, $said, "{$found} bill", 1);

        $rent = RecurringBill::query()->create($ctx->ownerAttributes() + [
            'party_id' => $shop->supplier->id, 'name' => 'Rent', 'frequency' => 'monthly', 'interval_count' => 1, 'start_on' => '2026-10-01', 'next_run_on' => '2026-10-01', 'end_on' => '2026-11-30', 'status' => 'active',
            'days_until_due' => 14, 'currency' => 'ZAR', 'tax_inclusive' => false, 'document_type' => 'tax_invoice', 'created_by' => $shop->owner->id,
            'template' => [['description' => 'Office rent', 'gl_account_id' => $here['gl'], 'quantity' => '1', 'unit_price_cents' => 1_000_000, 'tax_code' => 'ZA_VAT_STD']],
        ]);
        $said = six('bills', $here);
        $dates = DB::table('bills')->where('recurring_bill_id', $rent->id)->orderBy('bill_date')->pluck('bill_date')->map(fn ($d) => substr((string) $d, 0, 10))->all();
        $say('the repeating bills run six times', $round, count($dates) >= 2 && $dates === array_values(array_unique($dates)), $said, 'bills for '.implode(', ', $dates), 6);

        $item = $in(fn () => app(StockKeeping::class)->saveItem($ctx, $shop->owner, ['name' => 'Bags', 'unit' => 'bags', 'opening' => '3']));
        $said = six('take', ['one' => $item->id] + $here);
        $left = $in(fn () => $item->fresh()->onHandE4()) / 10_000;
        $say('six people take one of three', $round, $left === 0, $said, "{$left} left", 3);

        $orders = app(PurchaseOrderWorkflow::class);
        $order = $orders->submit($shop->owner, $orders->saveDraft($ctx, $shop->owner, ['title' => 'Packaging', 'reason' => 'Running out', 'party_id' => $shop->supplier->id, 'lines' => [['description' => 'Bags', 'quantity' => '10', 'unit_price_cents' => 10_000]]]));
        $said = six('place', ['one' => $order->id] + $here);
        $next = DB::table('document_sequences')->where('team_id', $shop->company->id)->where('doc_type', 'purchase_order')->value('next_number');
        $say('one order placed by six', $round, (int) $next === 2, $said, 'numbered '.DB::table('purchase_orders')->where('id', $order->id)->value('number').", next is {$next}", 6);

        $line = $in(fn () => $order->fresh()->lines()->firstOrFail());
        $said = six('arrive', ['one' => $order->id, 'line' => $line->id] + $here);
        $came = (int) DB::table('purchase_receipt_lines')->where('purchase_order_line_id', $line->id)->sum('quantity_e4') / 10_000;
        $say('four of ten arrive, said by six', $round, $came <= 10, $said, "{$came} recorded of 10", null);

        $in(fn () => app(Periods::class)->closeThrough($ctx, CarbonImmutable::parse('2026-10-31'), $shop->owner));
        $period = AccountingPeriod::query()->forContext($ctx)->where('start_date', '2026-11-01')->first() ?? AccountingPeriod::query()->forContext($ctx)->orderByDesc('start_date')->firstOrFail();
        $said = six('close', ['one' => $period->id] + $here);
        $closed = DB::table('accounting_periods')->where('id', $period->id)->first();
        $late = $closed->closed_at === null ? 0 : DB::table('journal_entries')->where('period_id', $period->id)->where('posted_at', '>', Carbon::parse($closed->closed_at)->addSecond())->count();
        $say('a month closed while entries are added', $round, $late === 0, $said, "it is {$closed->status}, {$late} entries after it closed", null);

        $books = $in(fn () => app(GlVerifier::class)->verify($ctx));
        $say('the books after all that', $round, $books['ok'], [], json_encode(collect($books['checks'])->where('ok', false)->pluck('code')->all()), 0);
    }

    if (! $skip('sales')) {
        // ── selling ────────────────────────────────────────────────────────
        $sales = new class('sales') extends RaceSetUp
        {
            use BuildsSales;

            protected function inCompany(...$ignored): void {}
        };
        $sales->setUpSales();
        $ctx = $sales->ledger;
        $here = ['team' => $sales->company->id, 'me' => $sales->owner->id, 'account' => $sales->bank->id, 'party' => $sales->customer->id];

        $said = six('number', ['kind' => $kind = 'race_'.$round] + $here);
        $next = (int) DB::table('document_sequences')->where('team_id', $sales->company->id)->where('doc_type', $kind)->value('next_number');
        $say('the first numbers of a new kind of document, taken by six', $round, $next === 7, $said, 'the next one is '.$next, 6);

        $new = Team::factory()->create(['user_id' => $sales->owner->id, 'personal_team' => false, 'infodot_team_uuid' => (string) Str::uuid()]);
        $said = six('business', ['team' => $new->id] + $here);
        $found = $count('sales_profiles', ['team_id' => $new->id]);
        $series = $count('document_sequences', ['team_id' => $new->id]);
        $say('a business profile filled in for the first time by six', $round, $found === 1 && $series === 5, $said, "{$found} profile, {$series} number series", 6);

        $draft = $sales->draft(null, ['issue_date' => '2026-11-10']);
        $said = six('issue', ['one' => $draft->id] + $here);
        $next = DB::table('document_sequences')->where('team_id', $sales->company->id)->where('doc_type', 'invoice')->value('next_number');
        $found = $count('journal_entries', ['team_id' => $sales->company->id, 'source_id' => (string) $draft->id, 'status' => 'posted']);
        $say('one invoice issued by six', $round, (int) $next === 2 && $found === 1, $said, 'numbered '.DB::table('sales_documents')->where('id', $draft->id)->value('number').", {$found} journal entry", null);

        $drafts = array_map(fn (int $i): int => $sales->draft(null, ['issue_date' => '2026-11-10'])->id, range(1, 6));
        $said = six('issue', ['one' => $drafts] + $here);
        $numbers = DB::table('sales_documents')->whereIn('id', $drafts)->orderBy('number')->pluck('number')->implode(' ');
        $entries = DB::table('journal_entries')->where('team_id', $sales->company->id)->orderBy('entry_number')->pluck('entry_number')->all();
        $say('six invoices issued by six', $round, $numbers === 'INV-00002 INV-00003 INV-00004 INV-00005 INV-00006 INV-00007' && $entries === range(1, count($entries)) && count($entries) === 7, $said, "{$numbers}, ".count($entries).' journal entries in a row', 6);

        $said = six('receive', ['one' => $draft->id] + $here);
        $applied = (int) DB::table('payments')->where('team_id', $sales->company->id)->where('status', 'recorded')->sum('amount_cents');
        $say('one invoice paid by six', $round, $applied === 100_000, $said, ($applied / 100).' received for 1150', 1);

        foreach (['void' => 'cancelled', 'writeoff' => 'written off'] as $what => $word) {
            $invoice = $sales->issued(null, ['issue_date' => '2026-11-10']);
            $before = $count('journal_entries', ['team_id' => $sales->company->id]);
            $said = six($what, ['one' => $invoice->id] + $here);
            $found = $count('journal_entries', ['team_id' => $sales->company->id]) - $before;
            $say("one invoice {$word} by six", $round, $found === 1, $said, "{$found} new journal entry", null);
        }

        $template = SalesRecurringTemplate::create($ctx->ownerAttributes() + ['party_id' => $sales->customer->id, 'name' => 'Retainer', 'frequency' => 'monthly', 'every' => 1, 'start_date' => '2026-10-01', 'next_run_date' => '2026-10-01', 'mode' => 'draft',
            'currency' => 'ZAR', 'terms_days' => 14, 'status' => 'active', 'created_by' => $sales->owner->id, 'lines' => [['description' => 'Monthly retainer', 'quantity' => '1', 'unit_cents' => 500_000, 'tax_code' => 'ZA_VAT_STD']]]);
        $said = six('invoices', $here);
        $dates = DB::table('sales_documents')->where('recurring_template_id', $template->id)->orderBy('issue_date')->pluck('issue_date')->all();
        $say('the repeating invoices run six times', $round, count($dates) >= 2 && $dates === array_values(array_unique($dates)), $said, count($dates).' invoices', 6);
    }

    if (! $skip('books')) {
        // ── controls and planning ──────────────────────────────────────────
        $tax = new class('tax') extends RaceSetUp
        {
            use BuildsTaxFixtures;
        };
        $ctx = $tax->taxLedger();
        $team = $tax->acme->id;
        $here = ['team' => $team, 'me' => $tax->people['owner']->id, 'uuid' => $tax->acme->infodot_team_uuid, 'gl' => $tax->glByName('Bank charges', $ctx)];

        $said = six('role', ['one' => $tax->people['member']->id] + $here);
        $found = $count('ledger_member_roles', ['team_id' => $team, 'member_user_id' => $tax->people['member']->id]);
        $say('one role given six times', $round, $found <= 1, $said, "{$found} role", null);
        $said = six('role', ['one' => $tax->people['manager']->id] + $here);
        $found = $count('ledger_member_roles', ['team_id' => $team, 'member_user_id' => $tax->people['manager']->id]);
        $say('one role lowered six times', $round, $found === 1, $said, "{$found} role", 6);

        $said = six('limit', $here);
        $found = $count('spend_limits', ['team_id' => $team]);
        $say('one spending limit set by six', $round, $found === 1, $said, "{$found} limit", 6);

        $preset = array_key_first(array_filter(ApprovalPresets::all(), fn (array $p) => $p['subject']->enforced()));
        $said = six('preset', ['preset' => $preset] + $here);
        $found = $count('approval_policies', ['team_id' => $team, 'preset_key' => $preset]);
        $say('one ready-made rule switched on six times', $round, $found === 1, $said, "{$found} rule", 6);

        $approvals = app(ApprovalPolicies::class);
        $approvals->create($tax->people['owner'], $ctx, ['subject_type' => 'budget', 'name' => 'Plans', 'threshold_cents' => 100_000, 'currency' => 'ZAR', 'steps_required' => 1]);
        $plan = fn (int $cents): PlanBudget => LedgerContext::run($ctx, function () use ($ctx, $tax, $here, $cents): PlanBudget {
            $made = app(PlanBudgets::class)->create($ctx, $tax->people['bookkeeper'], ['name' => 'Plan '.Str::random(6), 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'currency' => 'ZAR']);
            app(PlanBudgets::class)->setLines($made, [['gl_account_id' => $here['gl'], 'annual' => $cents]]);

            return $made;
        });
        $big = $plan(5_000_000);
        LedgerContext::run($ctx, fn () => app(PlanBudgets::class)->submit($big, $tax->people['bookkeeper']));
        $request = ApprovalRequest::query()->forContext($ctx)->where('approvable_id', $big->id)->latest('id')->first();
        if ($request !== null) {
            $said = six('decide', ['one' => $request->id] + $here);
            $found = $count('approval_decisions', ['approval_request_id' => $request->id]);
            [$is, $planIs] = [DB::table('approval_requests')->where('id', $request->id)->value('status'), DB::table('plan_budgets')->where('id', $big->id)->value('status')];
            $say('one plan approved and rejected', $round, $found === 1 && $is === $planIs, $said, "{$found} decision, the request is {$is}, the plan {$planIs}", null);
        }
        $small = $plan(1_200);
        $said = six('plan', ['one' => $small->id] + $here);
        $approvedAt = DB::table('plan_budgets')->where('id', $small->id)->first();
        $writes = DB::table('finance_audit_log')->where('subject_type', 'plan_budget')->where('subject_id', $small->id)->orderBy('id')->pluck('action')->all();
        $sent = array_search('updated', $writes, true);
        $after = $sent === false ? [] : array_slice($writes, $sent + 1);
        $say('a plan changed while it is sent in', $round, ! in_array('lines_replaced', $after, true), $said, "it is {$approvedAt->status}, history ".implode(' ', $writes), null);

        // ── tax ────────────────────────────────────────────────────────────
        $said = six('profile', $here);
        $found = $count('tax_profiles', ['team_id' => $team]);
        $say('one tax profile saved by six', $round, $found === 1, $said, "{$found} profile", 6);

        $said = six('deadlines', $here);
        $found = $count('tax_deadlines', ['team_id' => $team]);
        $say('the tax calendar made six times', $round, $found > 0, $said, "{$found} deadlines", 6);

        $said = six('payroll', $here);
        $found = $count('tax_payroll_runs', ['team_id' => $team, 'source' => 'manual']);
        $say('one payroll month entered by six', $round, $found === 1, $said, "{$found} month", 6);
        $said = six('import', array_diff_key($here, ['team' => 1]));
        $found = $count('tax_payroll_runs', ['team_id' => $team, 'source' => 'hr_import']);
        $say('one payroll month sent by Dot.HR six times', $round, $found === 1, $said, "{$found} month", 6);

        $tax->sale('2026-09-10', 100_000);
        $tax->purchase('2026-09-15', 40_000);
        $said = six('return', $here);
        $found = $count('tax_returns', ['team_id' => $team]);
        $say('one VAT return started by six', $round, $found === 1, $said, "{$found} return", 6);
        $return = TaxReturn::query()->forContext($ctx)->sole();

        $said = six('adjust', ['one' => $return->id] + $here);
        $row = $return->fresh();
        $kept = count($row->figures['adjustments'] ?? []);
        $say('a return prepared while it is corrected', $round, $row->status !== 'prepared' || $kept === $count('tax_return_adjustments', ['tax_return_id' => $return->id]), $said, "it is {$row->status}, {$kept} of {$count('tax_return_adjustments', ['tax_return_id' => $return->id])} corrections in its figures", null);
        if ($row->status === 'draft') {
            LedgerContext::run($ctx, fn () => app(TaxReturnService::class)->prepare($ctx, $row, app(TaxProfiles::class)->forLedger($ctx), $tax->people['owner']));
        }
        $said = six('settle', ['one' => $return->id] + $here);
        $found = DB::table('journal_entries')->where('team_id', $team)->where('source_id', 'like', 'vat_settlement:%')->count();
        $say('one VAT settlement posted by six', $round, $found === 1, $said, "{$found} journal entry", null);
        $said = six('submitted', ['one' => $return->id] + $here);
        $found = $count('finance_audit_log', ['team_id' => $team, 'subject_type' => 'tax_return', 'action' => 'submission_recorded']);
        $say('one VAT return handed in by six', $round, $return->fresh()->status === 'submitted' && $found === 1, $said, "it is {$return->fresh()->status}, recorded {$found} times", 1);
        $said = six('revise', ['one' => $return->id] + $here);
        $found = $count('tax_returns', ['team_id' => $team]);
        $say('one revision started by six', $round, $found === 2, $said, ($found - 1).' revision', 1);

        $said = six('provision', $here);
        $found = DB::table('journal_entries')->where('team_id', $team)->where('source_id', 'like', 'income_tax_provision:%')->count();
        $say('one tax provision posted by six', $round, $found === 1, $said, "{$found} journal entry", 1);
        $said = six('provisional', $here);
        $found = $count('tax_provisional_payments', ['team_id' => $team]);
        $say('one provisional payment planned by six', $round, $found === 1, $said, "{$found} plan", 6);

        $fresh = LedgerContext::company($tax->company($tax->people['owner'], 'New books'));
        $said = six('prepare', ['team' => $fresh->teamId, 'me' => $tax->people['owner']->id]);
        $found = $count('ledger_settings', ['team_id' => $fresh->teamId]);
        $codes = DB::table('gl_accounts')->where('team_id', $fresh->teamId)->pluck('code');
        $say('new books opened by six', $round, $found === 1 && $codes->count() === $codes->unique()->count(), $said, "{$found} setting, {$codes->count()} accounts", 6);
    }

    if (! $skip('billing')) {
        // ── billing ────────────────────────────────────────────────────────
        $platform = BillingPlatform::query()->create(['code' => $code = 'race'.Str::lower(Str::random(6)), 'name' => 'Race']);
        $here = ['platform' => $platform->id];
        $from = (int) DB::table('billing_audit')->max('sequence');
        $said = six('audit', []);
        $numbers = DB::table('billing_audit')->where('sequence', '>', $from)->orderBy('sequence')->pluck('sequence')->all();
        $say('six lines in the billing record', $round, count($numbers) === 6 && app(BillingAudit::class)->verify() === [], $said, count($numbers).' lines, the chain holds: '.(app(BillingAudit::class)->verify() === [] ? 'yes' : 'no'), 6);

        $said = six('account', ['uuid' => $uuid = (string) Str::uuid()] + $here);
        $found = $count('billing_accounts', ['infodot_company_uuid' => $uuid]);
        $say('one billing account opened by six', $round, $found === 1, $said, "{$found} account", 6);
        $payer = BillingAccount::query()->where('infodot_company_uuid', $uuid)->firstOrFail();

        $said = six('event', ['one' => $payer->id] + $here);
        $numbers = DB::table('billing_events_out')->where('billing_account_id', $payer->id)->orderBy('sequence')->pluck('sequence')->implode(' ');
        $say('six messages for one platform', $round, $numbers === '1 2 3 4 5 6', $said, "numbered {$numbers}", 6);

        $said = six('product', ['code' => $code.'.thing'] + $here);
        $found = $count('billing_products', ['code' => $code.'.thing']);
        $say('one product registered six times', $round, $found === 1, $said, "{$found} product", 6);
        $product = BillingProduct::query()->where('code', $code.'.thing')->firstOrFail();
        $product->forceFill(['status' => BillingProduct::APPROVED])->save();
        $prices = array_map(fn (int $i) => app(PriceBook::class)->propose($product, 'month', 150_000 + $i, true, 'Owner')->id, range(0, 5));
        $said = six('price', ['one' => $prices]);
        $open = DB::table('billing_prices')->where('billing_product_id', $product->id)->where('status', 'approved')->whereNull('valid_to')->count();
        $say('six prices approved at once', $round, $open === 1, $said, "{$open} price in force", null);

        $subscribe = function () use ($payer, $platform): BillingSubscription {
            $made = BillingSubscription::query()->create(['uuid' => (string) Str::uuid(), 'billing_account_id' => $payer->id, 'billing_platform_id' => $platform->id, 'status' => BillingSubscription::PENDING, 'interval' => 'month', 'total_cents' => 300_000, 'currency' => 'ZAR', 'customer_email' => 'accounts@acme.test']);
            $made->forceFill(['paystack_reference' => 'bil_'.str_replace('-', '', $made->uuid), 'paystack_plan_code' => 'PLN_race'])->save();
            BillingInvoices::open($made, ['lines' => [], 'subtotal_cents' => 260_870, 'vat_rate' => 15, 'vat_cents' => 39_130, 'total_cents' => 300_000, 'currency' => 'ZAR']);

            return $made;
        };
        $subscription = $subscribe();
        $said = six('paid', ['reference' => $subscription->paystack_reference]);
        $found = $count('billing_payments', ['billing_subscription_id' => $subscription->id]);
        $say('one payment reported six times', $round, $found === 1 && $subscription->fresh()->status === 'active', $said, "{$found} payment, the subscription is {$subscription->fresh()->status}", 6);

        $said = six('askback', ['reference' => $subscription->paystack_reference] + $here);
        $asked = (int) DB::table('billing_refunds')->where('billing_platform_id', $platform->id)->sum('amount_cents');
        $say('six ask for 1000 back of 3000', $round, $asked === 300_000, $said, ($asked / 100).' asked for', 3);
        $refund = BillingRefund::query()->where('billing_payment_id', BillingPayment::query()->where('billing_subscription_id', $subscription->id)->value('id'))->firstOrFail();
        $said = six('payback', ['one' => $refund->id, 'people' => $people->pluck('id')->all()]);
        $found = DB::table('billing_audit')->where('subject_id', $refund->uuid)->whereIn('action', ['refund.approved', 'refund.rejected'])->count();
        $say('one refund approved and rejected', $round, $found === 1, $said, "decided {$found} times, it is {$refund->fresh()->status}", 1);

        $subscription = $subscribe();
        $said = six('stop', ['one' => $subscription->id, 'reference' => $subscription->paystack_reference]);
        $is = $subscription->fresh();
        $found = $count('billing_payments', ['billing_subscription_id' => $is->id]);
        $say('a subscription stopped while it is paid', $round, $found === 1 && ($is->status === 'cancelled' || ($is->status === 'ended' && $is->needs_review)), $said, "{$found} payment, it is {$is->status}".($is->needs_review ? ' and marked for a person to look at' : ''), null);
    }
}

echo $bad === 0 ? "EVERY RACE CAME OUT RIGHT\n" : "{$bad} RACES WENT WRONG\n";
exit($bad === 0 ? 0 : 1);
