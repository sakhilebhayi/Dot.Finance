<?php

namespace Tests\Feature\Purchases;

use App\Http\Middleware\ResolveLedgerContext;
use App\Models\FinanceAuditLog;
use App\Models\Purchases\PurchaseOrder;
use App\Models\Purchases\PurchaseReceipt;
use App\Models\Purchases\PurchaseSetting;
use App\Models\User;
use App\Services\Controls\ApprovalService;
use App\Services\Purchases\PurchaseOrderWorkflow;
use App\Support\Ledger\LedgerContextManager;
use App\Support\Ledger\OwnClaimsOnly;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BuildsPurchases;
use Tests\TestCase;

/** Owner, 2026-12-27: an ordinary member may ask for something to be bought only where the business has said so. */
class MemberPurchaseRequestsTest extends TestCase
{
    use BuildsPurchases;
    use RefreshDatabase;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();
        config(['purchases.orders.enabled' => true]);
        $this->setUpPurchases();
        $this->person = $this->memberOf($this->company, 'member');
    }

    private function as(User $user): static
    {
        return $this->actingAs($user->fresh())->withSession([LedgerContextManager::SESSION_KEY => $this->company->id]);
    }

    private function allow(bool $yes = true): void
    {
        $this->as($this->owner)->put(route('controls.members.purchase-requests'), $yes ? ['members_may_request' => '1'] : [])->assertSessionHasNoErrors()->assertRedirect();
    }

    private function request(User $by, string $title = 'Boxes'): PurchaseOrder
    {
        return app(PurchaseOrderWorkflow::class)->saveDraft($this->ctx, $by, ['title' => $title, 'reason' => 'Running out', 'party_id' => null, 'lines' => [['description' => 'Box', 'quantity' => '3', 'unit_price_cents' => 1_000]]]);
    }

    private function form(array $over = []): array
    {
        return $over + ['title' => 'Gloves', 'reason' => 'The old ones are torn', 'lines' => [['description' => 'Gloves', 'quantity' => '2', 'unit_price' => '50.00']]];
    }

    public function test_it_is_off_until_someone_says_so_and_then_only_their_pages_open(): void
    {
        $mine = $this->request($this->person);
        $this->as($this->person)->get(route('purchases.orders.index'))->assertForbidden();
        $this->as($this->person)->get(route('purchases.orders.show', $mine))->assertForbidden();
        $this->as($this->person)->post(route('purchases.orders.store'), $this->form())->assertForbidden();
        $this->as($this->person)->get(route('purchases.claims.index'))->assertOk()->assertDontSee(route('purchases.orders.index'), false)->assertDontSee('purchase requests');

        $this->allow();
        $this->as($this->person)->get(route('purchases.claims.index'))->assertOk()->assertSee(route('purchases.orders.index'), false)->assertSee('expense claims and purchase requests');
        $this->as($this->person)->get(route('purchases.orders.show', $mine))->assertOk();

        $this->allow(false);
        $this->as($this->person)->get(route('purchases.orders.show', $mine))->assertForbidden();
        $this->assertNotNull($mine->fresh());
    }

    public function test_every_other_page_about_the_ledger_stays_closed_when_it_is_on(): void
    {
        $this->allow();
        $order = $this->request($this->person);
        $checked = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();
            if (! in_array(ResolveLedgerContext::class, $route->gatherMiddleware(), true) || in_array($name, [...OwnClaimsOnly::OPEN, ...OwnClaimsOnly::OPEN_FOR_REQUESTS, 'dashboard'], true)) {
                continue;
            }
            $url = '/'.preg_replace('/\{[^}]+\}/', (string) $order->id, $route->uri());
            $this->assertContains($this->as($this->person)->call($route->methods()[0], $url)->getStatusCode(), [403, 404], $name);
            $checked++;
        }
        $this->assertGreaterThan(200, $checked);
        foreach (OwnClaimsOnly::OPEN_FOR_REQUESTS as $name) {
            $this->assertTrue(Route::has($name), $name);
        }
    }

    public function test_only_someone_who_manages_members_changes_it_and_it_is_in_the_audit_log(): void
    {
        foreach (['bookkeeper', 'accountant', 'approver', 'viewer'] as $role) {
            $this->as($this->member($role))->put(route('controls.members.purchase-requests'), ['members_may_request' => '1'])->assertForbidden();
        }
        $this->as($this->person)->put(route('controls.members.purchase-requests'), ['members_may_request' => '1'])->assertForbidden();
        $this->assertFalse(PurchaseSetting::membersMayRequest($this->ctx));

        $this->as($this->member('manager'))->put(route('controls.members.purchase-requests'), ['members_may_request' => '1'])->assertRedirect();
        $this->assertTrue(PurchaseSetting::membersMayRequest($this->ctx));
        $this->assertTrue(PurchaseSetting::forLedger($this->ctx)->vat_registered, 'the other settings are untouched');
        $this->assertStringContainsString('members_may_request', FinanceAuditLog::query()->withoutGlobalScopes()->where('subject_type', 'purchase_setting')->latest('id')->firstOrFail()->toJson());
        $this->as($this->owner)->get(route('controls.members.index'))->assertOk()->assertSee('Purchase requests from ordinary members')->assertSee('Own claims and requests');
        $this->as($this->member('accountant'))->get(route('controls.members.index'))->assertOk()->assertSee('The owner or a finance manager decides this.');
    }

    public function test_one_business_does_not_decide_for_another(): void
    {
        $this->allow();
        $other = $this->company($this->user(), 'Another Ltd');
        $other->users()->attach($this->person->id, ['role' => 'member']);
        $this->actingAs($this->person->fresh())->withSession([LedgerContextManager::SESSION_KEY => $other->id])->get(route('purchases.orders.index'))->assertForbidden();
        $this->actingAs($this->person->fresh())->withSession([LedgerContextManager::SESSION_KEY => 'personal'])->put(route('controls.members.purchase-requests'), ['members_may_request' => '1'])->assertForbidden();
    }

    public function test_a_member_asks_and_it_always_waits_for_an_approver(): void
    {
        $this->allow();
        $this->as($this->person)->get(route('purchases.orders.create'))->assertOk()->assertDontSee($this->supplier->name)->assertDontSee('name="party_id"', false)->assertDontSee(route('purchases.bills.index'), false);
        $this->as($this->person)->post(route('purchases.orders.store'), $this->form(['party_id' => $this->supplier->id, 'submit_now' => '1']))->assertSessionHasNoErrors();
        $order = PurchaseOrder::query()->forContext($this->ctx)->sole();
        $this->assertSame(['awaiting_approval', $this->person->id, null], [$order->status, $order->created_by, $order->party_id]);

        $this->as($this->person)->post(route('controls.approvals.approve', app(ApprovalService::class)->latestFor($order)))->assertForbidden();
        $this->as($this->person)->post(route('purchases.orders.withdraw', $order))->assertSessionHasNoErrors();
        $this->assertSame('draft', $order->fresh()->status);
    }

    public function test_they_see_and_touch_only_their_own(): void
    {
        $this->allow();
        $this->request($this->person, 'My gloves');
        $theirs = $this->request($this->owner, 'Secret safe');

        $this->as($this->person)->get(route('purchases.orders.index'))->assertOk()->assertSee('My gloves')->assertDontSee('Secret safe');
        $this->as($this->person)->get(route('purchases.orders.index', ['q' => 'Secret', 'mine' => 0]))->assertOk()->assertDontSee('Secret safe');
        $this->as($this->person)->get(route('purchases.orders.show', $theirs))->assertForbidden();
        $this->as($this->person)->get(route('purchases.orders.edit', $theirs))->assertForbidden();
        $this->as($this->person)->get(route('purchases.orders.create', ['from' => $theirs->id]))->assertForbidden();
        $this->as($this->person)->delete(route('purchases.orders.destroy', $theirs))->assertForbidden();
        $this->as($this->person)->post(route('purchases.orders.submit', $theirs))->assertForbidden();
        $this->as($this->owner)->get(route('purchases.orders.index'))->assertOk()->assertSee('My gloves')->assertSee('Secret safe');
    }

    public function test_after_it_is_ordered_they_say_what_arrived_and_see_no_bills_or_pdf(): void
    {
        $this->allow();
        $orders = app(PurchaseOrderWorkflow::class);
        $order = $orders->submit($this->person, $this->request($this->person));
        app(ApprovalService::class)->approve($this->owner, app(ApprovalService::class)->latestFor($order));
        $this->as($this->person)->post(route('purchases.orders.place', $order), ['party_id' => $this->supplier->id])->assertForbidden();
        $order = $orders->place($this->owner, $order->fresh(), ['party_id' => $this->supplier->id]);
        $bill = $this->draftBill(['purchase_order_id' => $order->id]);

        $this->as($this->person)->post(route('purchases.orders.receive', $order), ['received_on' => '2026-11-09', 'arrived' => [$order->lines()->withoutGlobalScopes()->first()->id => '3']])->assertSessionHasNoErrors();
        $this->assertSame(1, PurchaseReceipt::query()->forContext($this->ctx)->count());
        $this->as($this->person)->get(route('purchases.orders.show', $order))->assertOk()->assertSee('Deliveries')->assertSee($this->supplier->name)
            ->assertDontSee('Bills for this order')->assertDontSee(route('purchases.bills.show', $bill), false)->assertDontSee(route('purchases.suppliers.show', $this->supplier), false)->assertDontSee('Download PDF')->assertDontSee('Billed');
        $this->as($this->person)->get(route('purchases.orders.pdf', $order))->assertForbidden();
        $this->as($this->person)->post(route('purchases.orders.close', $order), ['close_reason' => 'x'])->assertForbidden();
        $this->as($this->owner)->get(route('purchases.orders.show', $order))->assertOk()->assertSee('Bills for this order')->assertSee('Download PDF')->assertSee('Billed');
    }

    public function test_a_supplier_someone_else_chose_survives_the_members_edit(): void
    {
        $this->allow();
        $order = $this->request($this->person);
        PurchaseOrder::query()->forContext($this->ctx)->whereKey($order->id)->update(['party_id' => $this->supplier->id]);
        $this->as($this->person)->put(route('purchases.orders.update', $order), $this->form(['version' => $order->fresh()->version]))->assertSessionHasNoErrors();
        $this->assertSame(['Gloves', $this->supplier->id], [$order->fresh()->title, $order->fresh()->party_id]);
    }

    public function test_with_the_whole_feature_off_the_setting_is_gone_and_opens_nothing(): void
    {
        $this->allow();
        config(['purchases.orders.enabled' => false]);
        $this->as($this->owner)->get(route('controls.members.index'))->assertOk()->assertDontSee('Purchase requests from ordinary members');
        $this->as($this->owner)->put(route('controls.members.purchase-requests'), ['members_may_request' => '1'])->assertNotFound();
        $this->assertContains($this->as($this->person)->get(route('purchases.orders.index'))->getStatusCode(), [403, 404]);
        $this->as($this->person)->get(route('purchases.claims.index'))->assertOk()->assertDontSee('purchase requests');
    }
}
