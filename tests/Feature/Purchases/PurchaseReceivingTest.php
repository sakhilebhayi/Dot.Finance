<?php

namespace Tests\Feature\Purchases;

use App\Models\Purchases\Bill;
use App\Models\Purchases\PurchaseOrder;
use App\Models\Purchases\PurchaseReceipt;
use App\Models\User;
use App\Services\Purchases\PurchaseMatch;
use App\Services\Purchases\PurchaseOrderWorkflow;
use App\Services\Purchases\PurchasesException;
use App\Support\Ledger\LedgerContext;
use App\Support\Ledger\LedgerContextManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsPurchases;
use Tests\TestCase;

/** R7: what arrived on an order, and the supplier's bill compared with both. */
class PurchaseReceivingTest extends TestCase
{
    use BuildsPurchases;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['purchases.orders.enabled' => true]);
        $this->setUpPurchases();
    }

    private function as(User $user): static
    {
        return $this->actingAs($user->fresh())->withSession([LedgerContextManager::SESSION_KEY => $this->company->id]);
    }

    /** Ten bags at 100.00 and two labels at 50.00, ordered today. */
    private function order(array $over = [], ?User $by = null): PurchaseOrder
    {
        $orders = app(PurchaseOrderWorkflow::class);
        $draft = $orders->saveDraft($this->ctx, $by ?? $this->owner, $over + ['title' => 'Packaging', 'reason' => 'Running out', 'party_id' => $this->supplier->id, 'lines' => [
            ['description' => 'Bags', 'quantity' => '10', 'unit_price_cents' => 10_000], ['description' => 'Labels', 'quantity' => '2', 'unit_price_cents' => 5_000],
        ]]);

        $placed = $orders->place($this->owner, $orders->submit($this->owner, $draft), []);

        return LedgerContext::run($this->ctx, fn () => $placed->load('lines'));
    }

    /** @param array<int, string> $quantities in the order of the lines */
    private function arrive(PurchaseOrder $order, array $quantities, ?User $by = null, array $over = [])
    {
        return $this->as($by ?? $this->owner)->post(route('purchases.orders.receive', $order), $over + ['received_on' => '2026-11-09', 'arrived' => array_combine($order->lines->take(count($quantities))->modelKeys(), $quantities)]);
    }

    private function progress(PurchaseOrder $order): array
    {
        return array_map(fn ($p) => [$p['received'] / 10_000, $p['billed'] / 10_000], array_values(app(PurchaseMatch::class)->progress($order->fresh())));
    }

    /** @param list<array<string, mixed>> $lines */
    private function bill(PurchaseOrder $order, array $lines, array $over = []): Bill
    {
        $ids = $order->lines->modelKeys();

        return $this->draftBill($over + ['purchase_order_id' => $order->id, 'lines' => array_map(fn ($l) => $this->line(['purchase_order_line_id' => isset($l['on']) ? $ids[$l['on']] : null] + array_diff_key($l, ['on' => 1])), $lines)]);
    }

    private function differences(Bill $bill): array
    {
        return app(PurchaseMatch::class)->differences($bill->fresh(['lines']));
    }

    public function test_goods_arrive_in_parts_and_a_wrong_delivery_is_undone_not_deleted(): void
    {
        $order = $this->order();
        $this->arrive($order, ['4', ''])->assertRedirect(route('purchases.orders.show', $order));
        $this->arrive($order, ['6', '1.5'], null, ['receipt_note' => 'One box wet']);
        $this->assertSame([[10, 0], [1.5, 0]], $this->progress($order));

        $wrong = PurchaseReceipt::query()->forContext($this->ctx)->latest('id')->firstOrFail();
        $this->as($this->owner)->post(route('purchases.orders.receipts.undo', $order), ['receipt_id' => $wrong->id])->assertSessionHasErrors('undo_reason');
        $this->as($this->owner)->post(route('purchases.orders.receipts.undo', $order), ['receipt_id' => $wrong->id, 'undo_reason' => 'Counted twice'])->assertSessionHasNoErrors();
        $this->assertSame([[4, 0], [0, 0]], $this->progress($order));
        $this->assertSame([2, 'Counted twice', $this->owner->id], [PurchaseReceipt::query()->forContext($this->ctx)->count(), $wrong->fresh()->undone_reason, $wrong->fresh()->undone_by]);
        $this->as($this->owner)->get(route('purchases.orders.show', $order))->assertOk()->assertSee('Counted twice')->assertSee('One box wet')->assertSee('6 still to come.');
    }

    public function test_the_same_delivery_sent_twice_counts_once(): void
    {
        $order = $this->order();
        $this->arrive($order, ['4'], null, ['client_token' => 'once']);
        $this->arrive($order, ['4'], null, ['client_token' => 'once']);
        $this->assertSame([[4, 0], [0, 0]], $this->progress($order));
    }

    public function test_what_cannot_be_recorded(): void
    {
        $order = $this->order();
        $this->arrive($order, ['0', ''])->assertSessionHasErrors();
        $this->arrive($order, ['-1'])->assertSessionHasErrors();
        $this->arrive($order, ['4'], null, ['received_on' => '2026-11-08'])->assertSessionHasErrors();
        $this->arrive($order, ['4'], null, ['received_on' => '2026-11-12'])->assertSessionHasErrors('received_on');
        $this->as($this->owner)->post(route('purchases.orders.receive', $order), ['received_on' => '2026-11-09', 'arrived' => [$this->order()->lines[0]->id => '4']])->assertSessionHasErrors();
        $this->assertSame(0, PurchaseReceipt::query()->forContext($this->ctx)->count());

        app(PurchaseOrderWorkflow::class)->close($this->owner, $order, 'Enough');
        $this->arrive($order, ['4'])->assertSessionHasErrors();
        $this->assertSame(0, PurchaseReceipt::query()->forContext($this->ctx)->count());
    }

    public function test_an_order_with_deliveries_is_closed_not_cancelled_and_anothers_delivery_is_not_found_here(): void
    {
        $order = $this->order();
        $this->as($this->owner)->get(route('purchases.orders.show', $order))->assertSee('Not going ahead?');
        $this->arrive($order, ['4']);
        $this->as($this->owner)->get(route('purchases.orders.show', $order))->assertDontSee('Not going ahead?');
        $this->as($this->owner)->post(route('purchases.orders.cancel', $order), ['cancel_reason' => 'x'])->assertSessionHasErrors();
        $this->assertSame('ordered', $order->fresh()->status);

        $receipt = PurchaseReceipt::query()->forContext($this->ctx)->sole();
        $this->as($this->owner)->post(route('purchases.orders.receipts.undo', $this->order()), ['receipt_id' => $receipt->id, 'undo_reason' => 'x'])->assertNotFound();
        $this->assertNull($receipt->fresh()->undone_at);
    }

    public function test_the_person_who_asked_may_say_what_arrived_and_another_reader_may_not(): void
    {
        $asker = $this->member('viewer');
        $order = $this->order([], $asker);
        $this->arrive($order, ['4'], $this->member('viewer'))->assertForbidden();
        $this->arrive($order, ['4'], $asker)->assertRedirect(route('purchases.orders.show', $order));
        $this->assertSame([[4, 0], [0, 0]], $this->progress($order));
        $this->as($asker)->get(route('purchases.orders.show', $order))->assertOk()->assertDontSee("Enter the supplier's bill", false);
        $this->as($this->owner)->get(route('purchases.orders.show', $order))->assertOk()->assertSee("Enter the supplier's bill", false);
    }

    public function test_a_bill_starts_with_what_arrived_and_is_not_billed_and_is_saved_against_the_order(): void
    {
        $order = $this->order();
        $match = app(PurchaseMatch::class);
        $this->assertSame(['10', '2'], array_column($match->billLines($order), 'quantity'));
        $this->arrive($order, ['6']);
        $this->assertSame(['6'], array_column($match->billLines($order), 'quantity'));

        $page = $this->as($this->owner)->get(route('purchases.bills.create', ['order' => $order->id]))->assertOk()->assertSee($order->number)->assertSee('value="100.00"', false);
        $page->assertSee('name="lines[0][purchase_order_line_id]" value="'.$order->lines[0]->id.'"', false)->assertSee('name="purchase_order_id" value="'.$order->id.'"', false);

        $this->as($this->owner)->post(route('purchases.bills.store'), [
            'party_id' => $this->supplier->id, 'purchase_order_id' => $order->id, 'bill_date' => '2026-11-09', 'supplier_reference' => 'A1', 'document_type' => 'tax_invoice', 'submit_now' => '1',
            'lines' => [['description' => 'Bags', 'gl_account_id' => $this->gl('6190')->id, 'quantity' => '6', 'unit_price' => '100.00', 'tax_code' => 'ZA_VAT_STD', 'purchase_order_line_id' => $order->lines[0]->id]],
        ])->assertSessionHasNoErrors();
        $bill = Bill::query()->forContext($this->ctx)->sole();
        $this->assertSame(['open', $order->id], [$bill->status, $bill->purchase_order_id]);
        $this->assertSame([[6, 6], [0, 0]], $this->progress($order));
        $this->assertSame([], $this->differences($bill));
        $this->as($this->owner)->get(route('purchases.bills.show', $bill))->assertOk()->assertSee('Agrees with the order');
        $this->as($this->owner)->get(route('purchases.orders.show', $order))->assertOk()->assertSee($bill->number);
        $this->assertSame([], $match->billLines($order));
    }

    public function test_every_difference_is_said(): void
    {
        $order = $this->order();
        $this->arrive($order, ['6', '3']);
        $bill = $this->bill($order, [
            ['on' => 0, 'description' => 'Bags', 'quantity' => '8', 'unit_price_cents' => 11_000], ['on' => 1, 'description' => 'Labels', 'quantity' => '3', 'unit_price_cents' => 5_000], ['description' => 'Delivery', 'unit_price_cents' => 9_900],
        ]);

        $this->assertSame([
            '“Delivery” is not on the order.',
            '“Bags”: 8 billed, but only 6 are recorded as arrived.',
            '“Bags”: billed at ZAR 110.00 each, ordered at ZAR 100.00.',
            '“Labels”: 3 billed, but 2 ordered.',
        ], $this->differences($bill));
    }

    public function test_a_discount_that_brings_the_price_to_what_was_agreed_is_no_difference(): void
    {
        $order = $this->order();
        $this->arrive($order, ['1']);
        $this->assertSame([], $this->differences($this->bill($order, [['on' => 0, 'quantity' => '1', 'unit_price_cents' => 12_500, 'discount_bp' => 2_000]])));
    }

    public function test_the_second_bill_for_the_same_goods_is_seen_and_a_void_or_draft_one_does_not_count(): void
    {
        $order = $this->order();
        $this->arrive($order, ['6']);
        $first = $this->bill($order, [['on' => 0, 'quantity' => '6', 'unit_price_cents' => 10_000]]);
        $second = $this->bill($order, [['on' => 0, 'quantity' => '5', 'unit_price_cents' => 10_000]]);
        $this->assertSame([], $this->differences($second));

        $first = $this->workflow()->submit($this->owner, $first);
        $this->assertSame(['“Bags”: 5 billed, after 6 on earlier bills, but only 6 are recorded as arrived.', '“Bags”: 5 billed, after 6 on earlier bills, but 10 ordered.'], $this->differences($second));
        $this->assertSame([], $this->differences($first->fresh()));

        $this->workflow()->void($this->owner, $first, 'Wrong');
        $this->assertSame([], $this->differences($second));
    }

    public function test_prices_are_not_compared_across_vat_or_currency(): void
    {
        $order = $this->order();
        $this->arrive($order, ['1']);
        $inclusive = $this->differences($this->bill($order, [['on' => 0, 'quantity' => '1', 'unit_price_cents' => 11_500]], ['tax_inclusive' => true]));
        $this->assertSame(['The order\'s prices exclude VAT and the bill\'s include it, so prices are not compared.'], $inclusive);
        $this->rate('USD', 'ZAR', '18.00');
        $this->assertStringContainsString('the bill is in USD', $this->differences($this->bill($order, [['on' => 0, 'quantity' => '1', 'unit_price_cents' => 600]], ['currency' => 'USD']))[0]);
    }

    public function test_save_and_submit_stops_at_the_draft_when_the_bill_differs_and_the_draft_can_still_be_submitted(): void
    {
        $order = $this->order();
        $this->as($this->owner)->post(route('purchases.bills.store'), [
            'party_id' => $this->supplier->id, 'purchase_order_id' => $order->id, 'bill_date' => '2026-11-09', 'document_type' => 'tax_invoice', 'submit_now' => '1',
            'lines' => [['description' => 'Bags', 'gl_account_id' => $this->gl('6190')->id, 'quantity' => '6', 'unit_price' => '100.00', 'tax_code' => 'ZA_VAT_STD', 'purchase_order_line_id' => $order->lines[0]->id]],
        ])->assertSessionHasNoErrors();
        $bill = Bill::query()->forContext($this->ctx)->sole();
        $this->assertSame('draft', $bill->status);
        $this->as($this->owner)->get(route('purchases.bills.show', $bill))->assertSee('Different from the order')->assertSee('but none are recorded as arrived');

        $this->as($this->owner)->post(route('purchases.bills.submit', $bill))->assertSessionHasNoErrors();
        $this->assertSame('open', $bill->fresh()->status);
    }

    public function test_whoever_approves_the_bill_sees_the_differences_first(): void
    {
        $this->policy('bill', 1);
        $order = $this->order();
        $keeper = $this->member('bookkeeper');
        $bill = $this->bill($order, [['on' => 0, 'quantity' => '6', 'unit_price_cents' => 10_000]]);
        $plain = $this->draftBill();
        $this->workflow()->submit($keeper, $bill);
        $this->workflow()->submit($keeper, $plain);

        $approver = $this->member('approver');
        $this->as($approver)->get(route('controls.approvals.index'))->assertOk()->assertSee('different from its purchase order')->assertSee('but none are recorded as arrived')->assertSee(route('purchases.bills.show', $bill));
        config(['purchases.orders.enabled' => false]);
        $this->as($approver)->get(route('controls.approvals.index'))->assertOk()->assertDontSee('different from its purchase order');
    }

    public function test_editing_a_bill_keeps_its_order_and_its_lines_links(): void
    {
        $order = $this->order();
        $bill = $this->bill($order, [['on' => 0, 'quantity' => '6', 'unit_price_cents' => 10_000]]);
        $this->as($this->owner)->get(route('purchases.bills.edit', $bill))->assertOk()->assertSee('name="lines[0][purchase_order_line_id]" value="'.$order->lines[0]->id.'"', false);
        $other = $this->order();
        $this->as($this->owner)->put(route('purchases.bills.update', $bill), [
            'party_id' => $this->supplier->id, 'purchase_order_id' => $other->id, 'bill_date' => '2026-11-09', 'document_type' => 'tax_invoice',
            'lines' => [['description' => 'Bags', 'gl_account_id' => $this->gl('6190')->id, 'quantity' => '7', 'unit_price' => '100.00', 'tax_code' => 'ZA_VAT_STD', 'purchase_order_line_id' => $order->lines[0]->id],
                ['description' => 'Other', 'gl_account_id' => $this->gl('6190')->id, 'quantity' => '1', 'unit_price' => '1.00', 'tax_code' => 'ZA_VAT_STD', 'purchase_order_line_id' => $other->lines[0]->id]],
        ])->assertSessionHasNoErrors();

        $fresh = $bill->fresh(['lines']);
        $this->assertSame([$order->id, [$order->lines[0]->id, null]], [$fresh->purchase_order_id, $fresh->lines->pluck('purchase_order_line_id')->all()]);
    }

    public function test_a_bill_from_another_supplier_or_for_an_unordered_request_is_refused(): void
    {
        $other = $this->supplier->replicate()->fill(['name' => 'Someone Else', 'tax_number' => null]);
        $other->save();
        $request = app(PurchaseOrderWorkflow::class)->saveDraft($this->ctx, $this->owner, ['title' => 'x', 'reason' => 'y', 'lines' => [['description' => 'x', 'quantity' => '1', 'unit_price_cents' => 1]]]);

        foreach ([['party_id' => $other->id, 'purchase_order_id' => $this->order()->id], ['purchase_order_id' => $request->id]] as $bad) {
            try {
                $this->draftBill($bad);
                $this->fail('It should have been refused.');
            } catch (PurchasesException $e) {
                $this->assertSame('bad_order', $e->reason);
            }
        }
        $this->as($this->owner)->get(route('purchases.bills.create', ['order' => $request->id]))->assertNotFound();
    }

    public function test_receiving_posts_nothing_and_bills_look_as_before_while_it_is_off(): void
    {
        $order = $this->order();
        $before = DB::table('journal_entries')->count();
        $this->arrive($order, ['10', '2']);
        $this->assertSame($before, DB::table('journal_entries')->count());
        $bill = $this->bill($order, [['on' => 0, 'quantity' => '99', 'unit_price_cents' => 10_000]]);

        config(['purchases.orders.enabled' => false]);
        $this->as($this->owner)->get(route('purchases.bills.show', $bill))->assertOk()->assertDontSee('the order');
        $this->as($this->owner)->get(route('purchases.bills.create', ['order' => $order->id]))->assertOk()->assertDontSee($order->number);
        $this->arrive($order, ['1'])->assertNotFound();
    }
}
