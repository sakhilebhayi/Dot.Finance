<?php

namespace Tests\Feature\Ea3;

use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Enums\FinanceRole;
use App\Models\Controls\LedgerMemberRole;
use App\Models\Team;
use App\Models\User;
use App\Support\Ledger\LedgerAccess;
use App\Support\Ledger\LedgerContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Jetstream\Http\Livewire\TeamMemberManager;
use Livewire\Livewire;
use Tests\Concerns\BuildsCompanyLedgers;
use Tests\TestCase;

/** EA-3 (S-02): InfoDot is the ceiling for who is in a company and who owns it; local add, invite and role changes are closed. */
class CompanyMembershipFollowsInfoDotTest extends TestCase
{
    use BuildsCompanyLedgers;
    use RefreshDatabase;

    /** @param  array<string, mixed>  $extra */
    private function sync(User $user, Team $company, string $role, array $extra = []): void
    {
        app(SyncTeamsFromInfoDot::class)($user->fresh(), ['teams' => [['id' => 1, 'uuid' => $company->infodot_team_uuid, 'name' => $company->name, 'personal' => false, 'role' => $role] + $extra], 'current_team_uuid' => null]);
    }

    public function test_a_local_owner_cannot_add_a_member_to_a_company(): void
    {
        $owner = $this->user();
        $company = $this->company($owner);
        $stranger = $this->user();

        $this->actingAs($owner);
        Livewire::test(TeamMemberManager::class, ['team' => $company])
            ->set('addTeamMemberForm', ['email' => $stranger->email, 'role' => 'admin'])
            ->call('addTeamMember')
            ->assertStatus(403);

        $this->assertFalse($stranger->fresh()->belongsToTeam($company));
        $this->assertNull(LedgerAccess::for($stranger->fresh(), LedgerContext::company($company)));
    }

    public function test_a_local_owner_cannot_invite_to_a_company_and_nothing_is_mailed(): void
    {
        Mail::fake();
        $owner = $this->user();
        $company = $this->company($owner);

        $this->actingAs($owner);
        Livewire::test(TeamMemberManager::class, ['team' => $company])
            ->set('addTeamMemberForm', ['email' => 'someone@example.test', 'role' => 'admin'])
            ->call('addTeamMember')
            ->assertStatus(403);

        Mail::assertNothingSent();
        $this->assertSame(0, $company->teamInvitations()->count());
    }

    public function test_a_local_owner_cannot_change_a_members_role_on_a_company(): void
    {
        $owner = $this->user();
        $company = $this->company($owner);
        $member = $this->memberOf($company, 'viewer');

        $this->actingAs($owner);
        Livewire::test(TeamMemberManager::class, ['team' => $company])
            ->set('managingRoleFor', $member)
            ->set('currentRole', 'admin')
            ->call('updateRole')
            ->assertStatus(403);

        $this->assertTrue($member->fresh()->hasTeamRole($company->fresh(), 'viewer'));
    }

    public function test_a_hand_made_team_still_works_as_before(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $this->actingAs($owner);

        $this->assertTrue(Gate::allows('addTeamMember', $owner->currentTeam));
    }

    public function test_the_sign_in_sync_stamps_a_member_and_the_prune_command_removes_only_unstamped_ones(): void
    {
        $owner = $this->user();
        $company = $this->company($owner);
        $known = $this->memberOf($company, 'viewer');
        $local = $this->memberOf($company, 'admin');                 // a local grant InfoDot never confirmed
        LedgerMemberRole::create(['team_id' => $company->id, 'member_user_id' => $local->id, 'role' => FinanceRole::Accountant->value, 'granted_by' => $owner->id, 'granted_at' => now()]);

        $this->sync($known, $company, 'viewer');

        $this->assertNotNull(DB::table('team_user')->where('team_id', $company->id)->where('user_id', $known->id)->value('infodot_synced_at'));
        $this->assertNull(DB::table('team_user')->where('team_id', $company->id)->where('user_id', $local->id)->value('infodot_synced_at'));

        $this->artisan('finance:teams:prune-unknown')->assertSuccessful();
        $this->assertTrue($local->fresh()->belongsToTeam($company), 'a dry run removes nothing');

        $this->artisan('finance:teams:prune-unknown', ['--apply' => true])->assertSuccessful();

        $this->assertFalse($local->fresh()->belongsToTeam($company));
        $this->assertSame(0, LedgerMemberRole::query()->where('team_id', $company->id)->where('member_user_id', $local->id)->count(), 'their local finance role went with them');
        $this->assertTrue($known->fresh()->belongsToTeam($company));
        $this->assertSame($owner->id, $company->fresh()->user_id, 'the owner is never pruned');
    }

    public function test_the_infodot_owner_becomes_the_team_owner_even_when_an_admin_signed_in_first(): void
    {
        $admin = $this->user();
        $realOwner = $this->user();
        $company = new Team;
        $uuid = (string) Str::uuid();

        // the admin signs in first and so creates the team here
        app(SyncTeamsFromInfoDot::class)($admin, ['teams' => [['id' => 1, 'uuid' => $uuid, 'name' => 'Karoo Mining', 'personal' => false, 'role' => 'admin']], 'current_team_uuid' => null]);
        $company = Team::where('infodot_team_uuid', $uuid)->firstOrFail();
        $this->assertSame($admin->id, $company->user_id);

        // the real owner signs in
        app(SyncTeamsFromInfoDot::class)($realOwner, ['teams' => [['id' => 1, 'uuid' => $uuid, 'name' => 'Karoo Mining', 'personal' => false, 'role' => 'owner']], 'current_team_uuid' => null]);

        $company = $company->fresh();
        $this->assertSame($realOwner->id, $company->user_id);
        $this->assertTrue($realOwner->fresh()->ownsTeam($company));
        $this->assertSame(1, DB::table('team_user')->where('team_id', $company->id)->where('user_id', $admin->id)->count(), 'the admin stays on as a member');
        $this->assertSame(0, DB::table('team_user')->where('team_id', $company->id)->where('user_id', $realOwner->id)->count(), 'an owner has no membership row');
        $this->assertSame(FinanceRole::Owner, LedgerAccess::for($realOwner->fresh(), LedgerContext::company($company))->financeRole());
        $this->assertSame(FinanceRole::FinanceManager, LedgerAccess::for($admin->fresh(), LedgerContext::company($company))->financeRole());

        // signing in again changes nothing
        $this->sync($realOwner, $company, 'owner');
        $this->assertSame($realOwner->id, $company->fresh()->user_id);
    }

    public function test_an_admin_signing_in_later_never_takes_ownership(): void
    {
        $owner = $this->user();
        $admin = $this->user();
        $company = $this->company($owner);

        $this->sync($admin, $company, 'admin');

        $this->assertSame($owner->id, $company->fresh()->user_id);
    }
}
