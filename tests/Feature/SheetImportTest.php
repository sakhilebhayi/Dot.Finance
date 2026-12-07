<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\ImportSource;
use App\Models\Team;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Ledger\LedgerContextManager;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * R-81 Phase 2c: a sheet in one of the company's Dot.Sheet workbooks is imported into its books through the ordinary
 * review, and every transaction it creates points back to the workbook, the sheet and the content that was read.
 * Dot.Sheet is asked in the person's own name. With Dot Connect off (the default) none of it exists.
 */
class SheetImportTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const BOOK = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    private const CSV = "Date,Description,Amount\n2026-11-03,Coffee beans,-250.00\n2026-11-04,Catering deposit,1200.50\n";

    private FakeHub $hub;

    private User $user;

    private Team $acme;

    private Account $account;

    /** @var list<Request> what was sent to Dot.Sheet */
    private array $sent = [];

    /** @var array<string, array{0: mixed, 1: int, 2: array<string, string>}> Dot.Sheet's answers by path */
    private array $sheet = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Storage::fake('local');
        config([
            'ecosystem.infodot.entitlement_check' => false,
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'finance',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => 'finance-test-secret',
        ]);

        $this->hub = (new FakeHub)->install();
        $this->hub->elsewhere = function (Request $request) {
            $this->sent[] = $request;
            $path = (string) Str::after((string) parse_url($request->url(), PHP_URL_PATH), '/api/connect/v1');
            [$body, $status, $headers] = $this->sheet[$path] ?? [['error' => 'not_found'], 404, []];

            return Http::response($body, $status, $headers);
        };

        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
        $this->acme = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->hub->person(self::PERSON, self::ACME);
        $this->hub->people[self::PERSON]['companies'][0] = ['uuid' => self::ACME, 'name' => 'Acme', 'role' => 'owner', 'infodot_role' => 'owner', 'access' => ['allowed' => true, 'reason' => null]];
        $this->account = Account::factory()->forCompany($this->acme)->create(['name' => 'Cheque', 'currency' => 'ZAR']);

        $this->sheetHas();
    }

    // ---- helpers ---------------------------------------------------------------------------------

    private function sheetHas(string $csv = self::CSV, ?string $checksum = null): void
    {
        $this->sheet['/workbooks'] = [['company_uuid' => self::ACME, 'workbooks' => [
            ['uuid' => self::BOOK, 'name' => 'Till takings', 'updated_at' => '2026-12-01T08:00:00+00:00', 'sheets' => [['id' => 7, 'name' => 'November'], ['id' => 8, 'name' => 'December']]],
        ]], 200, []];
        $this->sheet['/workbooks/'.self::BOOK.'/sheets/7/csv'] = [$csv, 200, [
            'Content-Type' => 'text/csv', 'X-Dot-Document-Checksum' => $checksum ?? hash('sha256', $csv),
            'X-Dot-Document-Name' => rawurlencode('Till takings'), 'X-Dot-Sheet-Name' => rawurlencode('November'),
        ]];
        $this->sheet['/open'] = [['url' => 'https://sheet.hub.test/spreadsheets/41', 'label' => 'Till takings'], 200, []];
    }

    private function inBooks(?User $user = null): static
    {
        return $this->actingAs($user ?? $this->user)->withSession([LedgerContextManager::SESSION_KEY => $this->acme->id]);
    }

    private function read(array $overrides = []): TestResponse
    {
        return $this->inBooks()->post(route('transactions.import.sheet.read'), $overrides + ['account_id' => $this->account->id, 'source' => self::BOOK.':7']);
    }

    private function token(TestResponse $response): string
    {
        $response->assertSessionHasNoErrors()->assertRedirect();

        return basename((string) parse_url((string) $response->headers->get('Location'), PHP_URL_PATH));
    }

    private function import(string $token): TestResponse
    {
        return $this->inBooks()->post(route('transactions.import.store'), ['token' => $token, 'date_format' => 'ymd', 'amount_locale' => 'en']);
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_with_connect_off_there_is_no_sheet_import_and_dot_sheet_is_never_asked(): void
    {
        config(['dotconnect.enabled' => false]);

        $this->inBooks()->get(route('transactions.import.sheet'))->assertNotFound();
        $this->read()->assertNotFound();
        $this->inBooks()->get(route('transactions.import.create'))->assertOk()->assertDontSee('Import from Dot.Sheet');
        $this->assertSame([], $this->sent);
    }

    public function test_a_personal_ledger_has_no_sheet_import(): void
    {
        $this->actingAs($this->user)->get(route('transactions.import.sheet'))->assertNotFound();
        $this->actingAs($this->user)->get(route('transactions.import.create'))->assertOk()->assertDontSee('Import from Dot.Sheet');
        $this->assertSame([], $this->sent);
    }

    // ---- choosing ---------------------------------------------------------------------------------

    public function test_the_upload_page_offers_dot_sheet_and_the_picker_lists_workbooks_and_their_sheets(): void
    {
        $this->inBooks()->get(route('transactions.import.create'))->assertOk()->assertSee('Import from Dot.Sheet');

        $this->inBooks()->get(route('transactions.import.sheet', ['search' => 'till']))->assertOk()
            ->assertSee('Till takings')->assertSee('November')->assertSee('December')->assertSee(self::BOOK.':7', false)->assertSee('Cheque');

        $asked = $this->sent[0];
        $this->assertStringContainsString('search=till', $asked->url());
        $claims = json_decode(base64_decode(strtr(explode('.', Str::after($asked->header('Authorization')[0], 'Bearer '))[1], '-_', '+/')), true);
        $this->assertSame(self::PERSON, $claims['sub'] ?? $claims['person_uuid'] ?? null, 'Dot.Sheet is asked in the person\'s own name');
    }

    public function test_an_empty_answer_and_an_outage_are_said_plainly(): void
    {
        $this->sheet['/workbooks'] = [['workbooks' => []], 200, []];
        $this->inBooks()->get(route('transactions.import.sheet'))->assertOk()->assertSee('No workbooks to read yet.');
        $this->inBooks()->get(route('transactions.import.sheet', ['search' => 'zzz']))->assertOk()->assertSee('No workbook matches that name.');

        $this->sheet['/workbooks'] = [['error' => 'down'], 503, []];
        $this->inBooks()->get(route('transactions.import.sheet'))->assertOk()->assertSee('Dot.Sheet could not be reached');

        $this->sheet['/workbooks'] = [['error' => 'no_access'], 403, []];
        $this->inBooks()->get(route('transactions.import.sheet'))->assertOk()->assertSee('You do not have access');
    }

    public function test_someone_who_may_not_record_entries_cannot_read_a_sheet(): void
    {
        $viewer = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc']);
        $this->acme->users()->attach($viewer->id, ['role' => 'viewer']);
        $this->hub->person($viewer->infodot_user_uuid, self::ACME);
        $this->hub->people[$viewer->infodot_user_uuid]['companies'][0]['role'] = 'viewer';

        $this->inBooks($viewer)->get(route('transactions.import.sheet'))->assertForbidden();
        $this->inBooks($viewer)->post(route('transactions.import.sheet.read'), ['account_id' => $this->account->id, 'source' => self::BOOK.':7'])->assertForbidden();
        $this->assertSame([], $this->sent);
    }

    // ---- reading and importing -----------------------------------------------------------------

    public function test_a_sheet_is_reviewed_then_imported_and_every_transaction_points_back_to_it(): void
    {
        $token = $this->token($this->read());

        $this->inBooks()->get(route('transactions.import.preview', ['token' => $token]))->assertOk()
            ->assertSee('November in Till takings, read from Dot.Sheet just now')->assertSee('Coffee beans')->assertSee('keep a link back');
        $this->travel(5)->minutes();
        $this->inBooks()->get(route('transactions.import.preview', ['token' => $token]))->assertOk()->assertSee('read from Dot.Sheet 5 minutes ago');
        $this->travelBack();
        $this->assertSame(0, Transaction::withoutGlobalScopes()->count(), 'nothing is saved by reading');
        $this->assertSame(0, ImportSource::count());

        $this->import($token)->assertRedirect(route('transactions.index'))->assertSessionHas('status', '2 transactions imported.');

        $rows = Transaction::withoutGlobalScopes()->orderBy('date')->get();
        $this->assertCount(2, $rows);
        $this->assertSame([-25000, 120050], [$rows[0]->type === 'expense' ? -$rows[0]->amount_cents : $rows[0]->amount_cents, $rows[1]->amount_cents]);
        $this->assertSame($this->acme->id, $rows[0]->team_id);
        $this->assertNotNull($rows[0]->import_batch_id);
        $this->assertSame($rows[0]->import_batch_id, $rows[1]->import_batch_id);

        $source = ImportSource::sole();
        $this->assertSame($rows[0]->import_batch_id, $source->import_batch_id);
        $this->assertSame(['sheet', 'workbook', self::BOOK, 'Till takings', 'November'], [$source->platform, $source->record_type, $source->record_uuid, $source->label, $source->part]);
        $this->assertSame(hash('sha256', self::CSV), $source->checksum, 'the checksum is of exactly what was read');
        $this->assertSame($this->user->id, $source->imported_by);
        $this->assertNotNull($source->read_at);
    }

    public function test_reading_the_same_sheet_again_adds_nothing_and_records_no_second_source(): void
    {
        $this->import($this->token($this->read()));
        $this->import($this->token($this->read()))->assertSessionHas('status', fn ($status) => str_contains($status, '0 transactions imported') && str_contains($status, '2 already imported'));

        $this->assertSame(2, Transaction::withoutGlobalScopes()->count());
        $this->assertSame(1, ImportSource::count());
    }

    public function test_an_uploaded_file_records_no_source(): void
    {
        $response = $this->inBooks()->post(route('transactions.import.upload'), [
            'account_id' => $this->account->id, 'file' => UploadedFile::fake()->createWithContent('statement.csv', self::CSV),
        ]);
        $this->import($this->token($response));

        $this->assertSame(2, Transaction::withoutGlobalScopes()->count());
        $this->assertSame(0, ImportSource::count());
    }

    public function test_a_sheet_that_did_not_arrive_whole_or_is_refused_stages_nothing(): void
    {
        $this->sheetHas(self::CSV, str_repeat('0', 64));
        $this->read()->assertSessionHasErrors(['source' => 'The sheet did not arrive whole, so nothing was read. Try again.']);

        $this->sheet['/workbooks/'.self::BOOK.'/sheets/7/csv'] = [['error' => 'not_found'], 404, []];
        $this->read()->assertSessionHasErrors('source');

        $this->sheet['/workbooks/'.self::BOOK.'/sheets/7/csv'] = [['error' => 'too_large'], 413, []];
        $this->read()->assertSessionHasErrors(['source' => 'That sheet is larger than 5 MB. Import it a part at a time.']);

        $this->sheet['/workbooks/'.self::BOOK.'/sheets/7/csv'] = ['', 502, []];
        $this->read()->assertSessionHasErrors('source');

        $this->assertSame([], Storage::disk('local')->allFiles('finance-imports'));
    }

    public function test_the_choice_is_validated_and_the_account_must_be_in_this_ledger(): void
    {
        $this->read(['source' => '../../etc:7'])->assertSessionHasErrors('source');
        $this->read(['source' => self::BOOK])->assertSessionHasErrors('source');

        $elsewhere = Account::factory()->create(['user_id' => $this->user->id, 'team_id' => null]);
        $this->read(['account_id' => $elsewhere->id])->assertSessionHasErrors('account_id');

        $this->assertSame([], $this->sent);
    }

    // ---- tracing back -----------------------------------------------------------------------------

    public function test_a_transaction_shows_where_it_came_from_and_opens_the_workbook_through_dot_sheet(): void
    {
        $this->import($this->token($this->read()));
        $transaction = Transaction::withoutGlobalScopes()->firstOrFail();

        $this->inBooks()->get(route('transactions.edit', $transaction))->assertOk()
            ->assertSee('Where this came from')->assertSee('Imported from Dot.Sheet')->assertSee('Till takings, sheet November')->assertSee(substr(hash('sha256', self::CSV), 0, 16));

        $this->sent = [];
        $this->inBooks()->get(route('transactions.source', $transaction))->assertRedirect('https://sheet.hub.test/spreadsheets/41');
        $this->assertStringContainsString('type=workbook', $this->sent[0]->url());
        $this->assertStringContainsString('uuid='.self::BOOK, $this->sent[0]->url());
    }

    public function test_the_workbook_only_opens_at_dot_sheets_own_address_and_a_refusal_is_said_plainly(): void
    {
        $this->import($this->token($this->read()));
        $transaction = Transaction::withoutGlobalScopes()->firstOrFail();

        $this->sheet['/open'] = [['url' => 'https://evil.example/spreadsheets/41', 'label' => 'x'], 200, []];
        $this->inBooks()->from(route('transactions.edit', $transaction))->get(route('transactions.source', $transaction))
            ->assertRedirect(route('transactions.edit', $transaction))->assertSessionHasErrors('source');

        $this->sheet['/open'] = [['error' => 'not_found'], 404, []];
        $this->inBooks()->from(route('transactions.edit', $transaction))->get(route('transactions.source', $transaction))
            ->assertRedirect(route('transactions.edit', $transaction))->assertSessionHasErrors('source');
    }

    public function test_a_transaction_without_a_source_or_in_another_ledger_has_nothing_to_open(): void
    {
        $plain = Transaction::factory()->create(['account_id' => $this->account->id, 'user_id' => null, 'team_id' => $this->acme->id]);
        $this->inBooks()->get(route('transactions.source', $plain))->assertNotFound();
        $this->inBooks()->get(route('transactions.edit', $plain))->assertOk()->assertDontSee('Where this came from');

        $this->import($this->token($this->read()));
        $imported = Transaction::withoutGlobalScopes()->whereNotNull('import_batch_id')->firstOrFail();
        $stranger = User::factory()->withPersonalTeam()->create();
        $this->flushSession()->actingAs($stranger)->get(route('transactions.source', $imported))->assertNotFound();
    }

    public function test_the_import_is_in_the_audit_trail_with_its_source(): void
    {
        $this->import($this->token($this->read()));

        $meta = (string) DB::table('finance_audit_log')->where('action', 'imported')->latest('id')->value('changes');
        $this->assertStringContainsString(self::BOOK, $meta);
        $this->assertStringContainsString(hash('sha256', self::CSV), $meta);
    }
}
