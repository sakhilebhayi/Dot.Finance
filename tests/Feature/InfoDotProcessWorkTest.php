<?php

namespace Tests\Feature;

use App\Models\InfoDotWork;
use App\Models\Purchases\ExpenseClaim;
use App\Models\Purchases\PurchaseOrder;
use App\Models\Purchases\PurchaseSetting;
use App\Models\User;
use App\Services\Controls\ApprovalService;
use App\Services\InfoDot\FinanceWorkReceiver;
use App\Services\Purchases\PurchaseOrderWorkflow;
use Dot\Connect\Tests\Support\FakeHub;
use Dot\Connect\Work\WorkReceipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsPurchases;
use Tests\TestCase;

/**
 * Work contract 0.4 in Dot.Finance (InfoDot knowledge to execution, Phase 3): a process step asks the person it is given
 * to for an expense claim, a sales invoice or a supplier bill. The step becomes one request here, its link opens the
 * right form in the business's ledger, the document saved from it answers the step, and approving, issuing or paying it
 * finishes the step. Someone without the right here is refused, and InfoDot is told why.
 */
class InfoDotProcessWorkTest extends TestCase
{
    use BuildsPurchases;
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OWNER = '22222222-2222-4222-8222-222222222222';

    private const CLERK = '33333333-3333-4333-8333-333333333333';

    private const VIEWER = '44444444-4444-4444-8444-444444444444';

    private FakeHub $hub;

    private User $clerk;

    private User $viewer;

    private string $source;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->setUpPurchases();
        Carbon::setTestNow();

        config([
            'ecosystem.infodot.entitlement_check' => false,
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'finance',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);
        $this->hub = (new FakeHub)->install();

        $this->company->forceFill(['infodot_team_uuid' => self::COMPANY])->save();
        $this->owner->forceFill(['infodot_user_uuid' => self::OWNER])->save();
        $this->clerk = $this->member('bookkeeper');
        $this->clerk->forceFill(['infodot_user_uuid' => self::CLERK])->save();
        $this->viewer = $this->member('viewer');
        $this->viewer->forceFill(['infodot_user_uuid' => self::VIEWER])->save();

        $this->says(self::OWNER, 'Olu', 'owner');
        $this->says(self::CLERK, 'Lerato', 'editor');
        $this->says(self::VIEWER, 'Vusi', 'viewer');
        $this->source = 'infodot:process-step:'.Str::uuid();
    }

    /** What InfoDot says about a person in the company. */
    private function says(string $uuid, string $name, string $role): void
    {
        $this->hub->people[$uuid] = [
            'contract' => 1, 'platform' => 'finance',
            'person' => ['uuid' => $uuid, 'status' => 'active', 'name' => $name, 'email' => Str::lower($name).'@example.test', 'email_verified' => true],
            'active_company_uuid' => self::COMPANY,
            'companies' => [['uuid' => self::COMPANY, 'name' => $this->company->name, 'personal' => false, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'manager' : $role,
                'access' => ['allowed' => true, 'reason' => null]]],
        ];
    }

    /** @param  array<string, mixed>  $order */
    private function send(string $for = self::OWNER, array $order = [], string $company = self::COMPANY): TestResponse
    {
        $pass = $this->hub->pass(['aud' => 'finance', 'sub' => $for, 'use' => 'on_behalf', 'company' => $company, 'role' => 'owner', 'scope' => 'work.create']);

        $response = $this->withToken($pass)->postJson('/api/connect/v1/work', array_filter($order + [
            'source' => $this->source,
            'kind' => 'expense_claim',
            'title' => 'Claim the client visit',
            'assignee' => self::CLERK,
            'due_on' => '2026-12-14',
            'link' => 'https://infodot.test/business/x/processes/runs/1#step-2',
            'context' => 'Client visits (step 2)',
        ], fn ($value) => $value !== null));
        // The pass is for the API call only: the pages after it are opened signed in, without it.
        $this->flushHeaders();

        return $response;
    }

    private function work(): InfoDotWork
    {
        return InfoDotWork::where('source', $this->source)->firstOrFail();
    }

    /** @return array<string, mixed> one receipt, as the claim form posts it */
    private function claimForm(InfoDotWork $work): array
    {
        return [
            'title' => 'Client visit, Durban', 'claim_date' => now()->toDateString(), 'claimant_user_id' => $this->clerk->id, 'infodot_work' => $work->uuid,
            'lines' => [['spent_on' => now()->toDateString(), 'merchant' => 'Shell', 'description' => 'Fuel', 'receipt_type' => 'none', 'gl_account_id' => $this->gl('6170')->id, 'tax_code' => 'ZA_VAT_ZERO', 'gross' => '200.00']],
        ];
    }

    public function test_a_step_becomes_one_request_with_a_link_to_the_form(): void
    {
        $first = $this->send()->assertCreated()->json();
        $again = $this->send()->assertCreated()->json();

        $this->assertSame(1, InfoDotWork::count());
        $this->assertSame($first['ref'], $again['ref']);
        $this->assertSame(WorkReceipt::OPEN, $first['status']);
        $this->assertSame(route('infodot.work.open', $this->work()->uuid), $first['url']);
        $this->assertSame($this->clerk->id, $this->work()->assignee_id);
        $this->assertSame(0, ExpenseClaim::query()->withoutGlobalScopes()->count());
    }

    public function test_the_link_opens_the_claim_form_and_the_claim_saved_from_it_answers_the_step(): void
    {
        $this->send()->assertCreated();
        $work = $this->work();

        $this->actingAs($this->clerk)->get(route('infodot.work.open', $work->uuid))
            ->assertRedirect(route('purchases.claims.create', ['infodot_work' => $work->uuid]));
        $this->inCompany($this->clerk, $this->company)->get(route('purchases.claims.create', ['infodot_work' => $work->uuid]))
            ->assertOk()->assertSee('For the InfoDot process step "Claim the client visit"', false)->assertSee('Help with this step')->assertSee($this->help(), false)->assertSee($work->uuid);

        $this->inCompany($this->clerk, $this->company)->post(route('purchases.claims.store'), $this->claimForm($work))->assertRedirect();

        $claim = ExpenseClaim::query()->withoutGlobalScopes()->sole();
        $this->assertSame($claim->id, $work->fresh()->document_id);
        $this->assertSame(WorkReceipt::STARTED, FinanceWorkReceiver::receipt($work->fresh())->status);
        $this->assertSame(route('purchases.claims.show', $claim), FinanceWorkReceiver::receipt($work->fresh())->url);

        // Approved here: the step is done. The link now opens the claim.
        $claim->forceFill(['status' => 'approved'])->save();
        $this->assertSame(WorkReceipt::DONE, FinanceWorkReceiver::receipt($work->fresh())->status);
        $this->actingAs($this->clerk)->get(route('infodot.work.open', $work->uuid))->assertRedirect(route('purchases.claims.show', $claim));

        // A second claim from the same link does not take the step over.
        $this->inCompany($this->clerk, $this->company)->post(route('purchases.claims.store'), ['title' => 'Another'] + $this->claimForm($work))->assertRedirect();
        $this->assertSame($claim->id, $work->fresh()->document_id);
    }

    public function test_a_voided_document_cancels_the_step_and_a_deleted_draft_puts_it_back(): void
    {
        $this->send()->assertCreated();
        $work = $this->work();
        $this->inCompany($this->clerk, $this->company)->post(route('purchases.claims.store'), $this->claimForm($work))->assertRedirect();
        $claim = ExpenseClaim::query()->withoutGlobalScopes()->sole();

        $claim->forceFill(['status' => 'void'])->save();
        $this->assertSame(WorkReceipt::CANCELLED, FinanceWorkReceiver::receipt($work->fresh())->status);

        $claim->forceFill(['status' => 'draft'])->save();
        $claim->lines()->delete();
        $claim->delete();
        $this->assertSame(WorkReceipt::OPEN, FinanceWorkReceiver::receipt($work->fresh())->status);
        $this->inCompany($this->clerk, $this->company)->get(route('purchases.claims.create', ['infodot_work' => $work->uuid]))->assertSee($work->uuid);
    }

    public function test_a_bill_finishes_the_step_when_paid_and_an_invoice_when_issued(): void
    {
        $this->send(order: ['kind' => 'bill'])->assertCreated();
        $work = $this->work();
        $this->actingAs($this->clerk)->get(route('infodot.work.open', $work->uuid))
            ->assertRedirect(route('purchases.bills.create', ['infodot_work' => $work->uuid]));
        $this->inCompany($this->clerk, $this->company)->get(route('purchases.bills.create', ['infodot_work' => $work->uuid]))->assertOk()->assertSee($work->uuid);

        $bill = $this->draftBill(['supplier_reference' => 'B-1', 'lines' => [$this->line()]], $this->clerk);
        $work->forceFill(['document_id' => $bill->id])->save();
        $this->assertSame(WorkReceipt::STARTED, FinanceWorkReceiver::receipt($work->fresh())->status);
        $bill->forceFill(['status' => 'open'])->save();
        $this->assertSame(WorkReceipt::STARTED, FinanceWorkReceiver::receipt($work->fresh())->status);
        $bill->forceFill(['status' => 'paid'])->save();
        $this->assertSame(WorkReceipt::DONE, FinanceWorkReceiver::receipt($work->fresh())->status);

        $this->source = 'infodot:process-step:'.Str::uuid();
        $this->send(order: ['kind' => 'invoice'])->assertCreated();
        $invoice = $this->work();
        $this->actingAs($this->clerk)->get(route('infodot.work.open', $invoice->uuid))
            ->assertRedirect(route('sales.invoices.create', ['infodot_work' => $invoice->uuid]));
        $this->inCompany($this->clerk, $this->company)->get(route('sales.invoices.create', ['infodot_work' => $invoice->uuid]))->assertOk()->assertSee($invoice->uuid);
        $this->assertSame(['issued', 'partially_paid', 'paid', 'overdue'], FinanceWorkReceiver::finished('invoice'));
    }

    public function test_someone_without_the_right_here_is_refused_and_told_why(): void
    {
        $this->send(self::VIEWER)->assertStatus(422)->assertJson(['error' => 'refused', 'reason' => 'not_allowed']);
        $this->send(order: ['kind' => 'invoice', 'assignee' => self::VIEWER])->assertStatus(422)->assertJson(['reason' => 'assignee_not_allowed']);
        $this->send(order: ['kind' => 'payslip'])->assertStatus(422)->assertJson(['reason' => 'kind_unknown']);
        $this->send(company: '99999999-9999-4999-8999-999999999999')->assertStatus(422)->assertJson(['reason' => 'company_not_here']);

        $this->assertSame(0, InfoDotWork::count());
    }

    public function test_someone_without_a_recording_role_may_be_asked_for_their_own_claim(): void
    {
        $this->send(order: ['assignee' => self::VIEWER])->assertCreated();

        $this->inCompany($this->viewer, $this->company)->get(route('purchases.claims.create', ['infodot_work' => $this->work()->uuid]))->assertOk()->assertSee($this->work()->uuid);
    }

    public function test_the_link_is_closed_to_anyone_outside_the_business(): void
    {
        $this->send()->assertCreated();
        $stranger = $this->user();

        $this->actingAs($stranger)->get(route('infodot.work.open', $this->work()->uuid))->assertNotFound();
        $this->inCompany($this->viewer, $this->company)->get(route('purchases.claims.create', ['infodot_work' => $this->work()->uuid]))->assertDontSee($this->work()->uuid);
    }

    public function test_infodot_can_ask_where_its_steps_stand(): void
    {
        $this->send()->assertCreated();
        $pass = $this->hub->pass(['aud' => 'finance', 'sub' => 'platform:infodot', 'use' => 'service', 'scope' => 'work.read']);

        $work = $this->withToken($pass)->postJson('/api/connect/v1/work/status', ['company' => self::COMPANY, 'sources' => [$this->source, 'infodot:process-step:other']])
            ->assertOk()->json('work');

        $this->assertSame([$this->source], array_keys($work));
        $this->assertSame('open', $work[$this->source]['status']);
    }

    /** @return array<string, mixed> one thing to buy, as the request form posts it */
    private function requestForm(InfoDotWork $work, array $over = []): array
    {
        return $over + ['title' => 'Safety gloves', 'reason' => 'The old ones are torn', 'infodot_work' => $work->uuid, 'lines' => [['description' => 'Gloves', 'quantity' => '2', 'unit_price' => '50.00']]];
    }

    private function standing(InfoDotWork $work): string
    {
        return FinanceWorkReceiver::receipt($work->fresh())->status;
    }

    public function test_a_purchase_request_is_refused_while_purchase_orders_are_off(): void
    {
        config(['purchases.orders.enabled' => false]);
        $this->send(order: ['kind' => 'purchase_request'])->assertStatus(422)->assertJson(['reason' => 'kind_unknown']);
        $this->assertSame(0, InfoDotWork::count());

        // Switched off after a step was taken: the form's link no longer ties anything.
        config(['purchases.orders.enabled' => true]);
        $this->send(order: ['kind' => 'purchase_request'])->assertCreated();
        config(['purchases.orders.enabled' => false]);
        $this->inCompany($this->clerk, $this->company)->post(route('purchases.orders.store'), $this->requestForm($this->work()))->assertNotFound();
        $this->assertNull($this->work()->document_id);
    }

    public function test_a_purchase_request_answers_the_step_and_ordering_it_finishes_the_step(): void
    {
        config(['purchases.orders.enabled' => true]);
        $this->send(order: ['kind' => 'purchase_request', 'assignee' => self::VIEWER, 'title' => 'Ask for the gloves'])->assertCreated();
        $work = $this->work();
        $create = route('purchases.orders.create', ['infodot_work' => $work->uuid]);

        $this->actingAs($this->viewer)->get(route('infodot.work.open', $work->uuid))->assertRedirect($create);
        $this->inCompany($this->viewer, $this->company)->get($create)->assertOk()->assertSee('For the InfoDot process step "Ask for the gloves"', false)->assertSee($work->uuid);
        $this->inCompany($this->viewer, $this->company)->post(route('purchases.orders.store'), $this->requestForm($work, ['submit_now' => '1']))->assertSessionHasNoErrors()->assertRedirect();

        $order = PurchaseOrder::query()->withoutGlobalScopes()->sole();
        $this->assertSame($order->id, $work->fresh()->document_id);
        $this->assertSame('awaiting_approval', $order->status);
        $this->assertSame(WorkReceipt::STARTED, $this->standing($work));
        $this->actingAs($this->viewer)->get(route('infodot.work.open', $work->uuid))->assertRedirect(route('purchases.orders.show', $order));

        $approvals = app(ApprovalService::class);
        $approvals->approve($this->owner, $approvals->latestFor($order));
        $this->assertSame('approved', $order->fresh()->status);
        $this->assertSame(WorkReceipt::STARTED, $this->standing($work));

        $workflow = app(PurchaseOrderWorkflow::class);
        $workflow->place($this->clerk, $order->fresh(), ['party_id' => $this->supplier->id, 'ordered_on' => now()->toDateString()]);
        $this->assertSame(WorkReceipt::DONE, $this->standing($work));
        $workflow->close($this->clerk, $order->fresh(), 'All here');
        $this->assertSame(WorkReceipt::DONE, $this->standing($work));

        // A second request from the same link does not take the step over.
        $this->inCompany($this->viewer, $this->company)->post(route('purchases.orders.store'), $this->requestForm($work, ['title' => 'More']))->assertRedirect();
        $this->assertSame($order->id, $work->fresh()->document_id);
    }

    public function test_a_cancelled_request_does_not_finish_the_step_and_a_deleted_draft_puts_it_back(): void
    {
        config(['purchases.orders.enabled' => true]);
        $this->send(order: ['kind' => 'purchase_request'])->assertCreated();
        $work = $this->work();
        $this->inCompany($this->clerk, $this->company)->post(route('purchases.orders.store'), $this->requestForm($work))->assertRedirect();
        $draft = PurchaseOrder::query()->withoutGlobalScopes()->sole();
        $this->inCompany($this->clerk, $this->company)->delete(route('purchases.orders.destroy', $draft))->assertRedirect();
        $this->assertSame(WorkReceipt::OPEN, $this->standing($work));

        $this->inCompany($this->clerk, $this->company)->post(route('purchases.orders.store'), $this->requestForm($work, ['submit_now' => '1']))->assertRedirect();
        $order = PurchaseOrder::query()->withoutGlobalScopes()->sole();
        $this->assertSame('approved', $order->status);
        app(PurchaseOrderWorkflow::class)->cancel($this->clerk, $order, 'Not needed any more');
        $this->assertSame(WorkReceipt::CANCELLED, $this->standing($work));
    }

    public function test_only_the_person_asked_or_whoever_enters_bills_answers_a_purchase_request(): void
    {
        config(['purchases.orders.enabled' => true]);
        $this->send(self::VIEWER, ['kind' => 'purchase_request'])->assertStatus(422)->assertJson(['reason' => 'not_allowed']);

        $this->send(order: ['kind' => 'purchase_request', 'assignee' => self::OWNER])->assertCreated();
        $work = $this->work();
        $this->assertFalse($work->isOpenTo($this->viewer));
        $this->assertTrue($work->isOpenTo($this->clerk));
        $this->inCompany($this->viewer, $this->company)->post(route('purchases.orders.store'), $this->requestForm($work))->assertRedirect();
        $this->assertNull($work->fresh()->document_id);
    }

    public function test_an_ordinary_member_is_asked_only_when_the_business_lets_members_ask(): void
    {
        config(['purchases.orders.enabled' => true]);
        $member = $this->memberOf($this->company, 'member');
        $uuid = '55555555-5555-4555-8555-555555555555';
        $member->forceFill(['infodot_user_uuid' => $uuid])->save();
        $this->says($uuid, 'Mpho', 'member');
        $this->send(order: ['kind' => 'purchase_request', 'assignee' => $uuid])->assertStatus(422)->assertJson(['reason' => 'assignee_not_allowed']);

        PurchaseSetting::forLedger($this->ctx)->fill($this->ctx->ownerAttributes() + ['members_may_request' => true])->save();
        $this->send(order: ['kind' => 'purchase_request', 'assignee' => $uuid])->assertCreated();
        $this->inCompany($member, $this->company)->post(route('purchases.orders.store'), $this->requestForm($this->work()))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(WorkReceipt::STARTED, $this->standing($this->work()));
    }

    public function test_only_a_step_from_infodot_has_help(): void
    {
        $this->send()->assertCreated();
        $this->assertSame($this->help(), $this->work()->stepHelpUrl());

        foreach ([['link' => null], ['link' => 'http://infodot.test/x'], ['link' => 'javascript:alert(1)'], ['source' => 'brain:action:'.Str::uuid()]] as $change) {
            $this->assertNull($this->work()->forceFill($change)->stepHelpUrl());
        }
    }

    private function help(): string
    {
        return 'https://infodot.test/steps/'.Str::afterLast($this->work()->source, ':').'/help';
    }
}
