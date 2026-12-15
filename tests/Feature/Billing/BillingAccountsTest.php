<?php

namespace Tests\Feature\Billing;

use App\Models\Billing\BillingAccount;
use App\Models\Team;
use App\Models\User;
use App\Services\Billing\BillingAccess;
use App\Services\Billing\BillingAccounts;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CallsBillingApi;
use Tests\Concerns\SimulatesRaces;
use Tests\TestCase;

/** Central billing 2d: one billing account per business, platforms see only accounts they are linked to, people only their own. */
class BillingAccountsTest extends TestCase
{
    use CallsBillingApi;
    use RefreshDatabase;
    use SimulatesRaces;

    private const ACME = '8d1f6c1e-4b8a-4f43-9d1e-1f2a3b4c5d6e';

    private const OTHER = '1a2b3c4d-5e6f-4a1b-8c2d-3e4f5a6b7c8d';

    protected function setUp(): void
    {
        parent::setUp();
        $this->billingPlatform('mines');
        $this->billingPlatform('infodot');
    }

    private function open(string $company = self::ACME, string $platform = 'mines', array $body = [], string $key = 'acct-0001')
    {
        return $this->billingCall('POST', '/api/billing/v1/accounts', $body + ['company_uuid' => $company, 'name' => 'Acme Mining'], $platform, ['Idempotency-Key' => $key]);
    }

    public function test_a_platform_opens_one_account_per_company_and_a_second_platform_is_linked_to_the_same_one(): void
    {
        $id = $this->open(body: ['billing_email' => 'Accounts@Acme.test', 'vat_number' => '4123456789'])->assertStatus(201)
            ->assertJsonPath('account.company_uuid', self::ACME)->assertJsonPath('account.status', 'active')->json('account.id');
        $this->assertTrue(Str::isUuid($id));

        $this->open(platform: 'infodot', key: 'acct-0002')->assertOk()->assertJsonPath('account.id', $id);
        $this->open(key: 'acct-0003')->assertOk()->assertJsonPath('account.id', $id);

        $account = BillingAccount::sole();
        $this->assertSame(['infodot', 'mines'], $account->platforms()->orderBy('code')->pluck('code')->all());
        $this->assertSame('accounts@acme.test', $account->billing_email);
    }

    public function test_a_platform_never_sees_the_email_or_the_row_id(): void
    {
        $response = $this->open(body: ['billing_email' => 'accounts@acme.test'])->assertStatus(201);

        $this->assertStringNotContainsString('accounts@acme.test', $response->getContent());
        $this->assertSame(['id', 'company_uuid', 'status'], array_keys($response->json('account')));
        $this->assertStringNotContainsString('accounts@acme.test', (string) DB::table('billing_accounts')->value('billing_email'));
    }

    public function test_a_later_platform_fills_empty_fields_but_never_overwrites(): void
    {
        $this->open(body: ['billing_email' => 'first@acme.test'])->assertStatus(201);
        $this->open(platform: 'infodot', body: ['name' => 'Something Else', 'billing_email' => 'second@acme.test', 'vat_number' => '4123456789'], key: 'acct-0004')->assertOk();

        $account = BillingAccount::sole();
        $this->assertSame('Acme Mining', $account->name);
        $this->assertSame('first@acme.test', $account->billing_email);
        $this->assertSame('4123456789', $account->vat_number);
    }

    public function test_bad_input_is_refused_with_a_stable_code(): void
    {
        $this->open('not-a-uuid')->assertStatus(422)->assertJsonPath('error.code', 'company_uuid_invalid');
        $this->open(body: ['name' => ''], key: 'acct-0005')->assertStatus(422)->assertJsonPath('error.code', 'name_invalid');
        $this->open(body: ['billing_email' => 'nope'], key: 'acct-0006')->assertStatus(422)->assertJsonPath('error.code', 'billing_email_invalid');
        $this->open(body: ['vat_number' => '123'], key: 'acct-0007')->assertStatus(422)->assertJsonPath('error.code', 'vat_number_invalid');
        $this->assertSame(0, BillingAccount::count());
    }

    public function test_a_platform_reads_only_accounts_it_is_linked_to(): void
    {
        $id = $this->open()->json('account.id');

        $this->billingCall('GET', "/api/billing/v1/accounts/{$id}")->assertOk()->assertJsonPath('account.id', $id);
        $this->billingCall('GET', "/api/billing/v1/accounts/{$id}", platform: 'infodot')->assertStatus(404)->assertJsonPath('error.code', 'account_not_found');
        $this->billingCall('GET', '/api/billing/v1/accounts/'.Str::uuid())->assertStatus(404);
    }

    public function test_the_company_owner_and_infodot_admins_have_billing_access_and_others_do_not(): void
    {
        $owner = User::factory()->create(['infodot_user_uuid' => (string) Str::uuid()]);
        $admin = User::factory()->create(['infodot_user_uuid' => (string) Str::uuid()]);
        $editor = User::factory()->create(['infodot_user_uuid' => (string) Str::uuid()]);
        $outsider = User::factory()->create(['infodot_user_uuid' => (string) Str::uuid()]);
        $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $team->users()->attach($admin->id, ['role' => 'admin']);
        $team->users()->attach($editor->id, ['role' => 'editor']);
        $this->open()->assertStatus(201);
        $account = BillingAccount::sole();
        $access = app(BillingAccess::class);

        $this->assertSame('owner', $access->roleFor($owner, $account));
        $this->assertSame('billing_admin', $access->roleFor($admin, $account));
        $this->assertTrue($access->canPay($admin, $account));
        $this->assertNull($access->roleFor($editor, $account));
        $this->assertNull($access->roleFor($outsider, $account));

        // added by name: an editor may be given view-only billing access
        app(BillingAccounts::class)->addAdmin($account, $editor->infodot_user_uuid, 'viewer', 'Owner');
        $this->assertTrue($access->canView($editor, $account));
        $this->assertFalse($access->canPay($editor, $account));
        app(BillingAccounts::class)->removeAdmin($account, $editor->infodot_user_uuid);
        $this->assertFalse($access->canView($editor, $account));
    }

    public function test_owning_another_company_gives_no_access_to_this_one(): void
    {
        $other = User::factory()->create(['infodot_user_uuid' => (string) Str::uuid()]);
        Team::forceCreate(['user_id' => $other->id, 'name' => 'Other', 'personal_team' => false, 'infodot_team_uuid' => self::OTHER]);
        $this->open()->assertStatus(201);

        $this->assertNull(app(BillingAccess::class)->roleFor($other, BillingAccount::sole()));
    }

    public function test_an_admin_needs_a_known_role(): void
    {
        $this->open()->assertStatus(201);

        $this->expectExceptionObject(new DomainException('admin_invalid'));
        app(BillingAccounts::class)->addAdmin(BillingAccount::sole(), (string) Str::uuid(), 'superuser', 'Owner');
    }

    public function test_an_account_opened_by_two_requests_at_once_is_one_account_linked_once(): void
    {
        $mines = DB::table('billing_platforms')->where('code', 'mines')->value('id');
        $this->raceAfterQuery('from "billing_accounts" where "infodot_company_uuid"', function () use ($mines) {
            $id = DB::table('billing_accounts')->insertGetId([
                'uuid' => (string) Str::uuid(), 'infodot_company_uuid' => self::ACME, 'name' => 'Acme Mining', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('billing_account_platforms')->insert(['billing_account_id' => $id, 'billing_platform_id' => $mines, 'created_at' => now(), 'updated_at' => now()]);
        });

        $this->open()->assertSuccessful();

        $this->assertSame(1, BillingAccount::count());
        $this->assertSame(1, DB::table('billing_account_platforms')->count());
    }
}
