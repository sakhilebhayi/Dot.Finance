<?php

namespace Tests\Feature\Controls;

use App\Actions\Ecosystem\ApplyMembershipChange;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Enums\Capability;
use App\Enums\FinanceRole;
use App\Http\Middleware\ResolveLedgerContext;
use App\Models\Purchases\ExpenseClaim;
use App\Models\User;
use App\Services\Controls\ApprovalService;
use App\Services\Controls\LedgerRoles;
use App\Services\Purchases\ClaimWorkflow;
use App\Services\Shared\Attachments;
use App\Support\Ledger\InfoDotRole;
use App\Support\Ledger\LedgerAccess;
use App\Support\Ledger\LedgerContext;
use App\Support\Ledger\LedgerContextManager;
use App\Support\Ledger\OwnClaimsOnly;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsPurchases;
use Tests\TestCase;

/** Owner, 2026-12-25: an ordinary InfoDot member sees only their own expense claims here, until an owner or finance manager gives them a role. */
class OwnClaimsOnlyTest extends TestCase
{
    use BuildsPurchases;
    use RefreshDatabase;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();
        config(['purchases.orders.enabled' => true]);
        $this->setUpPurchases();
        $this->person = $this->memberOf($this->company, 'member')->fresh();
    }

    private function as(User $user): static
    {
        return $this->actingAs($user->fresh())->withSession([LedgerContextManager::SESSION_KEY => $this->company->id]);
    }

    private function claim(User $for, ?User $by = null, string $title = 'Client visit'): ExpenseClaim
    {
        return app(ClaimWorkflow::class)->saveDraft($this->ctx, $by ?? $for, [
            'title' => $title, 'claim_date' => '2026-11-04', 'claimant_user_id' => $for->id,
            'lines' => [['spent_on' => '2026-11-03', 'merchant' => 'Garage', 'description' => 'Fuel', 'receipt_type' => 'tax_invoice', 'gl_account_id' => $this->gl('6190')->id, 'tax_code' => 'ZA_VAT_STD', 'gross_cents' => 11_500]],
        ]);
    }

    private function form(array $over = []): array
    {
        return $over + ['title' => 'Taxi', 'claim_date' => '2026-11-04', 'lines' => [['spent_on' => '2026-11-03', 'merchant' => 'Taxi', 'description' => 'To the client', 'gl_account_id' => $this->gl('6190')->id, 'tax_code' => 'ZA_VAT_STD', 'gross' => '115.00']]];
    }

    // ---- the role --------------------------------------------------------------------------------

    public function test_the_exact_infodot_role_decides_and_never_raises_the_older_word(): void
    {
        foreach ([['owner', 'owner', 'admin'], ['admin', 'admin', 'admin'], ['editor', 'manager', 'editor'], ['editor', 'member', 'member'], ['editor', 'new word', 'member'], ['editor', null, 'editor'], ['viewer', 'manager', 'viewer'], ['', null, 'member'], ['something new', null, 'member']] as [$role, $exact, $here]) {
            $this->assertSame($here, InfoDotRole::here($role, $exact), $role.' / '.($exact ?? 'not sent'));
        }
    }

    public function test_sign_in_and_a_role_change_event_both_use_the_exact_role(): void
    {
        $sync = fn (string $exact) => app(SyncTeamsFromInfoDot::class)($this->person->fresh(), ['teams' => [['id' => 1, 'uuid' => $this->company->infodot_team_uuid, 'name' => $this->company->name, 'personal' => false, 'role' => 'editor', 'infodot_role' => $exact]], 'current_team_uuid' => null]);
        $role = fn () => LedgerAccess::for($this->person->fresh(), $this->ctx)->financeRole();

        $sync('manager');
        $this->assertSame(FinanceRole::Bookkeeper, $role());
        $sync('member');
        $this->assertSame(FinanceRole::Member, $role());

        $change = fn (string $exact) => app(ApplyMembershipChange::class)(['event' => 'member.role_changed', 'team_uuid' => $this->company->infodot_team_uuid, 'email' => $this->person->email, 'role' => 'editor', 'infodot_role' => $exact]);
        $change('manager');
        $this->assertSame(FinanceRole::Bookkeeper, $role());
        $change('member');
        $this->assertSame(FinanceRole::Member, $role());
    }

    public function test_an_answer_without_the_exact_role_never_makes_a_member_an_editor(): void
    {
        $here = fn () => SyncTeamsFromInfoDot::roleNow($this->company, $this->person);
        $sync = fn (array $role) => app(SyncTeamsFromInfoDot::class)($this->person->fresh(), ['teams' => [['id' => 1, 'uuid' => $this->company->infodot_team_uuid, 'name' => $this->company->name, 'personal' => false] + $role], 'current_team_uuid' => null]);
        $event = fn (array $role) => app(ApplyMembershipChange::class)(['event' => 'member.role_changed', 'team_uuid' => $this->company->infodot_team_uuid, 'email' => $this->person->email] + $role);
        $this->assertSame('member', $here());

        $sync(['role' => 'editor']);
        $this->assertSame('member', $here());
        $event(['role' => 'editor']);
        $this->assertSame('member', $here());

        // The exact role, or a word that needs no exact role, is followed.
        $event(['role' => 'editor', 'infodot_role' => 'manager']);
        $this->assertSame('editor', $here());
        $sync(['role' => 'editor']);
        $this->assertSame('editor', $here());
        $sync(['role' => 'editor', 'infodot_role' => 'member']);
        $this->assertSame('member', $here());
        $sync(['role' => 'admin']);
        $this->assertSame('admin', $here());
    }

    public function test_an_owner_can_let_a_member_into_the_books_and_the_role_survives_the_next_sign_in(): void
    {
        app(LedgerRoles::class)->assign($this->owner, $this->ctx, $this->person, FinanceRole::Bookkeeper);
        app(LedgerRoles::class)->reconcile($this->company, $this->person->fresh());

        $access = LedgerAccess::for($this->person->fresh(), $this->ctx);
        $this->assertTrue($access->can(Capability::RecordEntries));
        $this->as($this->person)->get(route('dashboard'))->assertOk();
        $this->assertFalse(FinanceRole::FinanceManager->canBeGrantedOn(FinanceRole::Member));
    }

    // ---- the books stay closed -------------------------------------------------------------------

    public function test_every_page_about_the_ledger_is_closed_to_them_unless_it_is_on_the_open_list(): void
    {
        $checked = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! in_array(ResolveLedgerContext::class, $route->gatherMiddleware(), true) || in_array($route->getName(), [...OwnClaimsOnly::OPEN, 'dashboard'], true)) {
                continue;
            }

            $url = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
            $method = $route->methods()[0];
            $status = $this->as($this->person)->call($method, $url)->getStatusCode();
            $this->assertContains($status, [403, 404], $method.' '.$url.' ('.$route->getName().') answered '.$status);
            $checked++;
        }

        $this->assertGreaterThan(200, $checked);
        $this->as($this->person)->get(route('dashboard'))->assertRedirect(route('purchases.claims.index'));
        foreach (['transactions.index', 'reports.cash-flow', 'purchases.bills.index', 'controls.members.index', 'search.suggest'] as $name) {
            $this->as($this->person)->get(route($name))->assertForbidden();
        }
    }

    public function test_the_open_list_names_real_pages(): void
    {
        foreach (OwnClaimsOnly::OPEN as $name) {
            $this->assertTrue(Route::has($name), $name);
        }
    }

    public function test_their_own_ledger_is_not_limited(): void
    {
        $this->actingAs($this->person)->withSession([LedgerContextManager::SESSION_KEY => 'personal'])->get(route('transactions.index'))->assertOk();
    }

    // ---- their claims ----------------------------------------------------------------------------

    public function test_they_see_their_own_claims_and_nobody_elses(): void
    {
        $mine = $this->claim($this->person, title: 'My fuel');
        $theirs = $this->claim($this->owner, title: 'Secret dinner');

        $page = $this->as($this->person)->get(route('purchases.claims.index'))->assertOk()->assertSee('My fuel')->assertDontSee('Secret dinner');
        $page->assertDontSee(route('transactions.index'), false)->assertDontSee(route('purchases.bills.index'), false);
        $this->as($this->person)->get(route('purchases.claims.show', $mine))->assertOk();
        $this->as($this->person)->get(route('purchases.claims.show', $theirs))->assertForbidden();
        $this->as($this->person)->get(route('purchases.claims.edit', $theirs))->assertForbidden();
        $this->as($this->person)->delete(route('purchases.claims.destroy', $theirs))->assertForbidden();
        $this->as($this->person)->post(route('purchases.claims.submit', $theirs))->assertForbidden();
    }

    public function test_they_claim_for_themselves_only(): void
    {
        $this->as($this->person)->get(route('purchases.claims.create'))->assertOk()->assertDontSee($this->owner->name);
        $this->as($this->person)->post(route('purchases.claims.store'), $this->form(['claimant_user_id' => $this->owner->id]))->assertSessionHasNoErrors()->assertRedirect();

        $claim = LedgerContext::run($this->ctx, fn () => ExpenseClaim::query()->latest('id')->firstOrFail());
        $this->assertSame($this->person->id, $claim->claimant_user_id);
    }

    public function test_a_claim_waits_for_an_approver_even_when_the_company_has_no_approval_policy(): void
    {
        $this->as($this->person)->post(route('purchases.claims.store'), $this->form(['submit_now' => 1]))->assertSessionHasNoErrors()->assertRedirect();
        $claim = LedgerContext::run($this->ctx, fn () => ExpenseClaim::query()->latest('id')->firstOrFail());
        $this->assertSame('awaiting_approval', $claim->status);
        $this->assertNull($claim->posted_entry_id);
        $this->as($this->person)->get(route('purchases.claims.show', $claim))->assertOk()->assertSee('Waiting for approval');

        $approvals = app(ApprovalService::class);
        $request = $approvals->latestFor($claim);
        $this->assertCount(0, $approvals->waitingFor($this->person->fresh(), $this->ctx));
        $this->assertCount(1, $approvals->waitingFor($this->owner->fresh(), $this->ctx));
        $this->as($this->owner)->get(route('controls.approvals.index'))->assertOk();

        $approvals->approve($this->owner, $request);
        $this->assertSame('open', $claim->fresh()->status);
        $this->as($this->person)->get(route('purchases.claims.show', $claim))->assertOk()->assertDontSee('Show the journal entry');
    }

    public function test_they_can_take_a_waiting_claim_back_but_never_post_it(): void
    {
        $claim = app(ClaimWorkflow::class)->submit($this->person, $this->claim($this->person));

        $this->as($this->person)->post(route('purchases.claims.post', $claim))->assertForbidden();
        $this->as($this->person)->post(route('purchases.claims.withdraw', $claim))->assertRedirect();
        $this->assertSame('draft', $claim->fresh()->status);
    }

    public function test_posting_directly_is_not_a_way_round_approval_for_a_bookkeeper_either(): void
    {
        $this->policy('expense', 5_000);
        $bookkeeper = $this->member('bookkeeper');
        $draft = $this->claim($bookkeeper);

        $this->as($bookkeeper)->post(route('purchases.claims.post', $draft))->assertSessionHasErrors('purchases');
        $this->assertSame('draft', $draft->fresh()->status);

        $waiting = app(ClaimWorkflow::class)->submit($bookkeeper, $draft->fresh());
        $this->as($bookkeeper)->post(route('purchases.claims.post', $waiting))->assertSessionHasErrors('purchases');
        $this->assertSame('awaiting_approval', $waiting->fresh()->status);
    }

    public function test_they_open_the_receipts_on_their_own_claims_only(): void
    {
        Storage::fake(config('attachments.disk', 'local'));
        $files = app(Attachments::class);
        $receipt = fn (ExpenseClaim $claim, string $name) => LedgerContext::run($this->ctx, fn () => $files->store(UploadedFile::fake()->image($name, random_int(20, 90), random_int(20, 90)), $claim->lines()->first(), $this->owner, false, $this->ctx));
        $mine = $receipt($this->claim($this->person), 'mine.png');
        $theirs = $receipt($this->claim($this->owner), 'theirs.png');

        $this->as($this->person)->get($files->url($mine))->assertOk();
        $this->as($this->person)->get($files->url($theirs))->assertForbidden();
    }
}
