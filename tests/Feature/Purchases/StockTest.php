<?php

namespace Tests\Feature\Purchases;

use App\Models\Accounting\JournalEntry;
use App\Models\Purchases\PurchaseOrder;
use App\Models\Purchases\PurchaseReceipt;
use App\Models\Purchases\StockItem;
use App\Models\Purchases\StockMovement;
use App\Models\User;
use App\Services\Purchases\PurchaseOrderWorkflow;
use App\Services\Purchases\StockKeeping;
use App\Support\Ledger\LedgerContext;
use App\Support\Ledger\LedgerContextManager;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\BuildsPurchases;
use Tests\TestCase;

/** Stock: a count is the sum of its movements, deliveries on an order add to it, and equipment is never counted. */
class StockTest extends TestCase
{
    use BuildsPurchases;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['purchases.orders.enabled' => true, 'purchases.stock.enabled' => true]);
        $this->setUpPurchases();
    }

    private function as(User $user): static
    {
        return $this->actingAs($user->fresh())->withSession([LedgerContextManager::SESSION_KEY => $this->company->id]);
    }

    private function item(string $name = 'Bags', ?string $opening = '5', array $over = []): StockItem
    {
        return app(StockKeeping::class)->saveItem($this->ctx, $this->owner, $over + ['name' => $name, 'unit' => 'bags', 'opening' => $opening]);
    }

    /** Ten bags and two labels, ordered today. */
    private function order(?User $by = null): PurchaseOrder
    {
        $orders = app(PurchaseOrderWorkflow::class);
        $draft = $orders->saveDraft($this->ctx, $by ?? $this->owner, ['title' => 'Packaging', 'reason' => 'Running out', 'party_id' => $this->supplier->id, 'lines' => [
            ['description' => 'Bags', 'quantity' => '10', 'unit_price_cents' => 10_000], ['description' => 'Label printer', 'quantity' => '2', 'unit_price_cents' => 5_000],
        ]]);
        $placed = $orders->place($this->owner, $orders->submit($this->owner, $draft), []);

        return LedgerContext::run($this->ctx, fn () => $placed->load('lines'));
    }

    /** @param list<string> $quantities */
    private function arrive(PurchaseOrder $order, array $quantities, ?User $by = null)
    {
        return $this->as($by ?? $this->owner)->post(route('purchases.orders.receive', $order), ['received_on' => '2026-11-09', 'arrived' => array_combine($order->lines->take(count($quantities))->modelKeys(), $quantities)]);
    }

    /** @param list<string> $choices in the order of the lines */
    private function goesTo(PurchaseOrder $order, array $choices, ?User $by = null)
    {
        return $this->as($by ?? $this->owner)->post(route('purchases.orders.goods', $order), ['goes_to' => array_combine($order->lines->take(count($choices))->modelKeys(), $choices)]);
    }

    private function onHand(StockItem $item): float
    {
        return LedgerContext::run($this->ctx, fn () => $item->fresh()->onHandE4() / 10_000);
    }

    /** @return list<string> */
    private function kinds(StockItem $item): array
    {
        return StockMovement::query()->forContext($this->ctx)->where('stock_item_id', $item->id)->orderBy('id')->pluck('kind')->all();
    }

    private function undo(PurchaseOrder $order, PurchaseReceipt $receipt)
    {
        return $this->as($this->owner)->post(route('purchases.orders.receipts.undo', $order), ['receipt_id' => $receipt->id, 'undo_reason' => 'Counted twice']);
    }

    private function receipt(): PurchaseReceipt
    {
        return PurchaseReceipt::query()->forContext($this->ctx)->latest('id')->firstOrFail();
    }

    public function test_while_it_is_off_nothing_shows_it_and_receiving_counts_nothing(): void
    {
        $item = $this->item();
        $order = $this->order();
        config(['purchases.stock.enabled' => false]);
        $this->as($this->owner)->get(route('purchases.stock.index'))->assertNotFound();
        $this->as($this->owner)->get(route('purchases.stock.show', $item))->assertNotFound();
        $this->goesTo($order, [(string) $item->id])->assertNotFound();
        $this->arrive($order, ['4'])->assertSessionHasNoErrors();
        $this->as($this->owner)->get(route('purchases.orders.show', $order))->assertOk()->assertDontSee('Where the goods go')->assertDontSee(route('purchases.stock.index'), false);
        $this->assertSame(['opening'], $this->kinds($item));
    }

    public function test_an_item_is_added_with_its_opening_count_once_and_its_name_is_not_used_twice(): void
    {
        $form = ['name' => 'Coffee beans', 'unit' => 'kg', 'opening' => '12.5', 'low_at' => '4', 'client_token' => 'once'];
        $this->as($this->owner)->post(route('purchases.stock.store'), $form)->assertSessionHasNoErrors()->assertRedirect();
        $this->as($this->owner)->post(route('purchases.stock.store'), $form)->assertSessionHasNoErrors();
        $item = StockItem::query()->forContext($this->ctx)->sole();
        $this->assertSame(12.5, $this->onHand($item));
        $this->as($this->owner)->post(route('purchases.stock.store'), ['name' => 'COFFEE beans', 'client_token' => 'two'] + $form)->assertSessionHasErrors('purchases');
        $this->as($this->owner)->post(route('purchases.stock.store'), ['name' => 'Milk', 'opening' => 'lots'] + $form)->assertSessionHasErrors('opening');
        $this->as($this->owner)->get(route('purchases.stock.index'))->assertOk()->assertSee('Coffee beans')->assertSee('12.5 kg');
        $this->as($this->owner)->put(route('purchases.stock.update', $item), ['name' => 'Coffee beans', 'unit' => 'kg', 'opening' => '99', 'low_at' => ''])->assertSessionHasNoErrors();
        $this->assertSame([12.5, null], [$this->onHand($item), $item->fresh()->low_at_e4]);
    }

    public function test_what_goes_out_and_comes_in_changes_the_count_and_no_more_can_go_than_there_is(): void
    {
        $item = $this->item();
        $move = fn (string $kind, string $quantity, array $over = []) => $this->as($this->owner)->post(route('purchases.stock.move', $item), $over + ['kind' => $kind, 'quantity' => $quantity, 'happened_on' => '2026-11-09']);
        $move('used', '2', ['client_token' => 'a'])->assertSessionHasNoErrors();
        $move('used', '2', ['client_token' => 'a']);
        $move('returned', '0.5');
        $this->assertSame(3.5, $this->onHand($item));
        $move('sold', '4')->assertSessionHasErrors('purchases');
        $move('used', '0')->assertSessionHasErrors('purchases');
        $move('used', '-1')->assertSessionHasErrors('purchases');
        $move('delivery', '1')->assertSessionHasErrors('kind');
        $move('used', '1', ['happened_on' => '2026-11-20'])->assertSessionHasErrors('happened_on');
        $this->assertSame(3.5, $this->onHand($item));
    }

    public function test_a_count_records_the_difference_and_a_count_of_none_is_an_answer(): void
    {
        $item = $this->item();
        $count = fn (string $n) => $this->as($this->owner)->post(route('purchases.stock.count', $item), ['counted' => $n]);
        $count('7')->assertSessionHas('status', 'Counted. That is 2 bags more than the record said.');
        $count('7')->assertSessionHas('status', 'Your count agrees with the record.');
        $count('0')->assertSessionHas('status', 'Counted. That is 7 bags fewer than the record said.');
        $count('')->assertSessionHasErrors('counted');
        $count('some')->assertSessionHasErrors('purchases');
        $this->assertSame([0.0, ['opening', 'count', 'count', 'count']], [$this->onHand($item), $this->kinds($item)]);
    }

    public function test_a_delivery_is_counted_and_undoing_it_takes_back_exactly_that(): void
    {
        $item = $this->item();
        $order = $this->order();
        $this->goesTo($order, [(string) $item->id, 'equipment'])->assertSessionHasNoErrors();
        $journals = JournalEntry::query()->forContext($this->ctx)->count();

        $this->arrive($order, ['4', '1']);
        $this->arrive($order, ['6']);
        $this->assertSame([15.0, 3], [$this->onHand($item), StockMovement::query()->forContext($this->ctx)->count()], 'equipment is never counted');
        $second = $this->receipt();
        $this->undo($order, $second)->assertSessionHasNoErrors();
        $this->undo($order, $second);
        $this->assertSame([9.0, ['opening', 'delivery', 'delivery', 'delivery_undone']], [$this->onHand($item), $this->kinds($item)]);
        $this->assertSame($journals, JournalEntry::query()->forContext($this->ctx)->count(), 'stock posts nothing to the books');
        $this->as($this->owner)->get(route('purchases.stock.show', $item))->assertOk()->assertSee($order->number)->assertSee('Counted twice')->assertSee('Acme Supplies');
    }

    public function test_undoing_a_delivery_after_the_goods_were_used_shows_that_a_count_is_needed(): void
    {
        $item = $this->item('Bags', null);
        $order = $this->order();
        $this->goesTo($order, [(string) $item->id]);
        $this->arrive($order, ['4']);
        $this->as($this->owner)->post(route('purchases.stock.move', $item), ['kind' => 'used', 'quantity' => '3', 'happened_on' => '2026-11-09']);
        $this->undo($order, $this->receipt())->assertSessionHasNoErrors();
        $this->assertSame(-3.0, $this->onHand($item));
        $this->as($this->owner)->get(route('purchases.stock.index', ['show' => 'low']))->assertSee('Needs a count')->assertSee('-3 bags');
        $this->as($this->owner)->post(route('purchases.stock.count', $item), ['counted' => '1']);
        $this->assertSame(1.0, $this->onHand($item));
    }

    public function test_goods_that_arrived_before_anyone_said_where_they_go_are_counted_then_and_once(): void
    {
        $asker = $this->member('viewer');
        $item = $this->item('Bags', null);
        $order = $this->order($asker);
        $this->arrive($order, ['4'], $asker);
        $wrong = $this->receipt();
        $this->arrive($order, ['6'], $asker);
        $this->undo($order, $wrong);
        $this->as($this->owner)->get(route('purchases.orders.show', $order))->assertOk()->assertSee('Suggested because the names match.');
        $this->assertSame(0.0, $this->onHand($item), 'a suggestion counts nothing');

        $this->goesTo($order, [(string) $item->id])->assertSessionHasNoErrors();
        $this->goesTo($order, [(string) $item->id])->assertSessionHasNoErrors();
        $this->assertSame(6.0, $this->onHand($item));

        $other = $this->item('Boxes', null);
        $this->goesTo($order, [(string) $other->id])->assertSessionHasErrors('purchases');
        $this->assertSame([6.0, 0.0], [$this->onHand($item), $this->onHand($other)]);
        $this->undo($order, $this->receipt());
        $this->goesTo($order, [(string) $other->id])->assertSessionHasNoErrors();
        $this->arrive($order, ['2']);
        $this->assertSame([0.0, 2.0], [$this->onHand($item), $this->onHand($other)]);
    }

    public function test_only_your_own_active_items_can_take_goods_and_only_once_approved(): void
    {
        $order = $this->order();
        $foreign = StockItem::query()->create(['team_id' => $this->company($this->user(), 'Other Ltd')->id, 'name' => 'Theirs', 'unit' => 'bags']);
        $away = $this->item();
        app(StockKeeping::class)->setActive($away, false);
        foreach ([(string) $foreign->id, (string) $away->id] as $choice) {
            $this->goesTo($order, [$choice])->assertSessionHasErrors('purchases');
        }
        $this->goesTo($order, ['anything'])->assertSessionHasErrors();
        $draft = app(PurchaseOrderWorkflow::class)->saveDraft($this->ctx, $this->owner, ['title' => 'Later', 'reason' => 'x', 'lines' => [['description' => 'Bags', 'quantity' => '1', 'unit_price_cents' => 100]]]);
        LedgerContext::run($this->ctx, fn () => $draft->load('lines'));
        $this->goesTo($draft, ['equipment'])->assertSessionHasErrors('purchases');
        $this->assertNull($order->lines->first()->fresh()?->goes_to);
        $this->as($this->owner)->get(route('purchases.stock.show', $foreign))->assertNotFound();
    }

    public function test_a_reader_sees_the_stock_and_changes_nothing_and_an_ordinary_member_sees_none(): void
    {
        $item = $this->item();
        $order = $this->order();
        $viewer = $this->member('viewer');
        $this->as($viewer)->get(route('purchases.stock.index'))->assertOk()->assertSee('Bags')->assertDontSee('Add a stock item');
        $this->as($viewer)->get(route('purchases.stock.show', $item))->assertOk()->assertDontSee('Record a change')->assertDontSee('Stop keeping it');
        $this->as($viewer)->post(route('purchases.stock.move', $item), ['kind' => 'used', 'quantity' => '1', 'happened_on' => '2026-11-09'])->assertForbidden();
        $this->as($viewer)->post(route('purchases.stock.count', $item), ['counted' => '1'])->assertForbidden();
        $this->as($viewer)->post(route('purchases.stock.store'), ['name' => 'X', 'unit' => 'x'])->assertForbidden();
        $this->goesTo($order, [(string) $item->id], $viewer)->assertForbidden();
        $this->as($viewer)->get(route('purchases.orders.show', $order))->assertOk()->assertDontSee('Where the goods go');
        $this->as($this->memberOf($this->company, 'member'))->get(route('purchases.stock.index'))->assertForbidden();
        $this->assertSame(5.0, $this->onHand($item));
    }

    public function test_running_low_is_said_at_the_level_the_business_set(): void
    {
        $item = $this->item('Bags', '5', ['low_at' => '4']);
        $this->item('Boxes', '1');
        $this->as($this->owner)->get(route('purchases.stock.show', $this->item('Milk', null)))->assertOk()->assertSee('None left');
        $this->as($this->owner)->get(route('purchases.stock.index'))->assertOk()->assertSee('None left');
        $low = fn () => $this->as($this->owner)->get(route('purchases.stock.index', ['show' => 'low']))->assertOk();
        $low()->assertSee('Nothing is running low.');
        $this->as($this->owner)->post(route('purchases.stock.move', $item), ['kind' => 'used', 'quantity' => '1', 'happened_on' => '2026-11-09']);
        $low()->assertSee('Running low')->assertDontSee('Boxes');
        $this->as($this->owner)->get(route('dashboard'))->assertSee('1 stock item is running low');
        $this->as($this->owner)->post(route('purchases.stock.keep', $item), ['keep' => '0']);
        $low()->assertSee('Nothing is running low.');
        $this->as($this->owner)->get(route('purchases.stock.index', ['show' => 'put_away']))->assertSee('Bags')->assertSee('No longer kept');
    }

    public function test_a_movement_is_never_changed_or_removed_and_the_database_knows_which_way_each_goes(): void
    {
        $item = $this->item();
        $movement = StockMovement::query()->forContext($this->ctx)->sole();
        foreach ([fn () => $movement->fill(['quantity_e4' => 1])->save(), fn () => $movement->delete()] as $change) {
            try {
                LedgerContext::run($this->ctx, $change);
                $this->fail('A movement was changed.');
            } catch (LogicException) {
                $this->assertSame(5.0, $this->onHand($item));
            }
        }
        $this->expectException(QueryException::class);
        DB::table('stock_movements')->insert(['team_id' => $this->company->id, 'stock_item_id' => $item->id, 'kind' => 'used', 'quantity_e4' => 10_000, 'happened_on' => '2026-11-09']);
    }

    public function test_search_finds_an_item_by_its_code(): void
    {
        $this->item('Bags', '5', ['code' => 'PKG-01']);
        $this->as($this->owner)->get(route('search.suggest', ['q' => 'pkg-01']))->assertOk()->assertSee('Bags');
    }
}
