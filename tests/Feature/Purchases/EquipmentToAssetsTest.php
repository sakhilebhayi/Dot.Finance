<?php

namespace Tests\Feature\Purchases;

use App\Models\Purchases\PurchaseOrder;
use App\Models\Purchases\PurchaseOrderLine;
use App\Models\Purchases\PurchaseReceipt;
use App\Models\Team;
use App\Models\User;
use App\Services\Purchases\PurchaseOrderWorkflow;
use App\Services\Purchases\PurchaseReceiving;
use App\Services\Purchases\StockKeeping;
use App\Support\Ledger\LedgerContext;
use App\Support\Ledger\LedgerContextManager;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsPurchases;
use Tests\TestCase;

/** Equipment that arrived on an order is offered to Dot.Assets, which reads its details in the person's own name. Off by default. */
class EquipmentToAssetsTest extends TestCase
{
    use BuildsPurchases;
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OWNER = '22222222-2222-4222-8222-222222222222';

    private FakeHub $hub;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->setUpPurchases();
        config([
            'purchases.orders.enabled' => true, 'purchases.stock.enabled' => true, 'purchases.assets_link.enabled' => true, 'ecosystem.infodot.entitlement_check' => false,
            'dotconnect.enabled' => true, 'dotconnect.platform' => 'finance', 'dotconnect.hub' => FakeHub::URL, 'dotconnect.secret' => Str::random(40),
        ]);
        $this->hub = (new FakeHub)->install();
        $this->hub->platforms[] = ['key' => 'assets', 'name' => 'Dot.Assets', 'url' => 'https://assets.hub.test', 'calls' => ['finance' => ['records.read']]];
        $this->hub->person(self::OWNER, self::COMPANY);
        $this->company->forceFill(['infodot_team_uuid' => self::COMPANY])->save();
        $this->owner->forceFill(['infodot_user_uuid' => self::OWNER])->save();
        $this->company->refresh();
        $this->owner->refresh();
    }

    /** An order of 10 bags and 2 label printers, the printers being equipment. */
    private function order(): PurchaseOrder
    {
        $orders = app(PurchaseOrderWorkflow::class);
        $draft = $orders->saveDraft($this->ctx, $this->owner, ['title' => 'Packaging', 'reason' => 'Running out', 'party_id' => $this->supplier->id, 'lines' => [
            ['description' => 'Bags', 'quantity' => '10', 'unit_price_cents' => 10_000], ['description' => 'Label printer', 'quantity' => '2', 'unit_price_cents' => 250_000],
        ]]);
        $order = $orders->place($this->owner, $orders->submit($this->owner, $draft), []);
        $order = LedgerContext::run($this->ctx, fn () => $order->load('lines'));
        app(StockKeeping::class)->assignLines($this->owner, $order, [$order->lines[1]->id => 'equipment']);

        return LedgerContext::run($this->ctx, fn () => $order->load('lines'));
    }

    private function arrive(PurchaseOrder $order, string $printers, string $on = '2026-11-09'): PurchaseReceipt
    {
        return app(PurchaseReceiving::class)->record($this->owner, $order, ['received_on' => $on, 'quantities' => [$order->lines[1]->id => $printers]]);
    }

    private function printer(PurchaseOrder $order): PurchaseOrderLine
    {
        return PurchaseOrderLine::query()->forContext($this->ctx)->findOrFail($order->lines[1]->id);
    }

    /** @param  array<string, mixed>  $claims */
    private function ask(string $uuid, array $claims = []): TestResponse
    {
        return $this->withToken($this->hub->pass($claims + ['aud' => 'finance', 'azp' => 'assets', 'sub' => self::OWNER, 'use' => 'on_behalf', 'role' => 'owner', 'scope' => 'records.read', 'company' => self::COMPANY]))
            ->getJson('/api/connect/v1/equipment/'.$uuid);
    }

    private function page(PurchaseOrder $order, ?User $by = null): TestResponse
    {
        return $this->flushHeaders()->actingAs(($by ?? $this->owner)->fresh())->withSession([LedgerContextManager::SESSION_KEY => $this->company->id])->get(route('purchases.orders.show', $order));
    }

    public function test_dot_assets_reads_what_arrived_and_only_what_arrived(): void
    {
        $order = $this->order();
        $uuid = (string) $this->printer($order)->equipment_uuid;
        $this->assertTrue(Str::isUuid($uuid));
        $this->assertNull($order->lines[0]->equipment_uuid);
        $this->ask($uuid)->assertNotFound();

        $this->arrive($order, '1');
        $second = $this->arrive($order, '1', '2026-11-12');
        $this->ask($uuid)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['company_uuid' => self::COMPANY, 'equipment' => [
            'uuid' => $uuid, 'description' => 'Label printer', 'delivered' => 2, 'delivered_on' => '2026-11-12', 'supplier' => $this->supplier->name, 'order_number' => $order->number,
            'currency' => 'ZAR', 'unit_price_cents' => 250_000, 'price_includes_vat' => (bool) $order->tax_inclusive,
        ]]);

        app(PurchaseReceiving::class)->undo($this->owner, $order, $second->id, 'Wrong box');
        $this->ask($uuid)->assertOk()->assertJsonPath('equipment.delivered', 1)->assertJsonPath('equipment.delivered_on', '2026-11-09');
    }

    public function test_the_reference_survives_a_change_of_mind_and_reads_nothing_while_the_line_is_not_equipment(): void
    {
        $order = $this->order();
        $this->arrive($order, '2');
        $uuid = (string) $this->printer($order)->equipment_uuid;

        app(StockKeeping::class)->assignLines($this->owner, $order, [$order->lines[1]->id => '']);
        $this->ask($uuid)->assertNotFound();
        app(StockKeeping::class)->assignLines($this->owner, $order, [$order->lines[1]->id => 'equipment']);
        $this->assertSame($uuid, $this->printer($order)->equipment_uuid);
        $this->ask($uuid)->assertOk();
    }

    public function test_nobody_reads_it_who_could_not_read_it_here(): void
    {
        $order = $this->order();
        $this->arrive($order, '2');
        $uuid = (string) $this->printer($order)->equipment_uuid;

        $member = User::factory()->create(['infodot_user_uuid' => (string) Str::uuid()]);
        $this->company->users()->attach($member, ['role' => 'member']);
        $stranger = User::factory()->create(['infodot_user_uuid' => (string) Str::uuid()]);
        $other = Team::forceCreate(['user_id' => $this->owner->id, 'name' => 'Other', 'personal_team' => false, 'infodot_team_uuid' => (string) Str::uuid()]);
        $other->users()->attach($this->owner, ['role' => 'owner']);

        $this->ask($uuid, ['sub' => $member->infodot_user_uuid])->assertNotFound();
        $this->ask($uuid, ['sub' => $stranger->infodot_user_uuid])->assertNotFound();
        $this->ask($uuid, ['company' => $other->infodot_team_uuid])->assertNotFound();
        $this->ask($uuid, ['azp' => 'sheet'])->assertForbidden();
        $this->ask($uuid, ['scope' => 'summary.read'])->assertForbidden();
        $this->getJson('/api/connect/v1/equipment/'.$uuid, ['Authorization' => ''])->assertUnauthorized();
    }

    public function test_the_order_page_offers_the_way_to_dot_assets_once_it_is_here(): void
    {
        $order = $this->order();
        $this->page($order)->assertOk()->assertDontSee('Add to Dot.Assets');
        $this->arrive($order, '2');
        $this->page($order)->assertOk()->assertSee('Label printer, 2 here.')->assertSee('https://assets.hub.test/assets/new/from-finance/'.$this->printer($order)->equipment_uuid, false);
        $this->page($order, $this->member('viewer'))->assertOk()->assertDontSee('Add to Dot.Assets');
    }

    public function test_no_link_is_shown_when_infodot_has_not_connected_the_two(): void
    {
        $this->hub->platforms[array_key_last($this->hub->platforms)]['calls'] = [];
        $order = $this->order();
        $this->arrive($order, '2');
        $this->page($order)->assertOk()->assertDontSee('Add to Dot.Assets');
    }

    public function test_each_switch_closes_it(): void
    {
        $order = $this->order();
        $this->arrive($order, '2');
        $uuid = (string) $this->printer($order)->equipment_uuid;

        foreach (['purchases.assets_link.enabled', 'purchases.stock.enabled', 'dotconnect.enabled'] as $switch) {
            config([$switch => false]);
            $this->ask($uuid)->assertNotFound();
            $this->page($order)->assertOk()->assertDontSee('Add to Dot.Assets');
            config([$switch => true]);
        }
        $this->ask($uuid)->assertOk();
    }

    public function test_equipment_marked_before_the_reference_existed_gets_one(): void
    {
        $order = $this->order();
        $migration = require database_path('migrations/2026_12_29_100000_add_equipment_uuid_to_purchase_order_lines.php');
        $migration->down();
        $migration->up();
        $lines = DB::table('purchase_order_lines')->orderBy('id')->pluck('equipment_uuid');
        $this->assertNull($lines[0]);
        $this->assertTrue(Str::isUuid((string) $lines[1]));
    }
}
