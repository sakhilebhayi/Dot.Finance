<?php

namespace Tests\Feature\Purchases;

use App\Enums\ApprovalSubject;
use App\Enums\Capability;
use App\Exceptions\Controls\ControlsViolation;
use App\Jobs\SendPurchaseOrder;
use App\Mail\PurchaseOrderMail;
use App\Models\Controls\ApprovalRequest;
use App\Models\Purchases\PurchaseOrder;
use App\Models\User;
use App\Services\Controls\ApprovalPolicies;
use App\Services\Controls\ApprovalService;
use App\Services\Purchases\PurchaseOrderRenderer;
use App\Services\Purchases\PurchaseOrderWorkflow;
use App\Services\Purchases\PurchasesException;
use App\Services\Sales\SalesProfiles;
use App\Support\Ledger\LedgerContext;
use App\Support\Ledger\LedgerContextManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsPurchases;
use Tests\TestCase;

/** R7: a request, its approval, and the numbered order it becomes. Nothing here is ever posted to the books. */
class PurchaseOrdersTest extends TestCase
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

    private function orders(): PurchaseOrderWorkflow
    {
        return app(PurchaseOrderWorkflow::class);
    }

    private function ask(User $by, array $over = []): PurchaseOrder
    {
        return $this->orders()->saveDraft($this->ctx, $by, $over + ['title' => 'Grinder', 'reason' => 'The old one broke', 'lines' => [['description' => 'Grinder', 'quantity' => '2', 'unit_price_cents' => 150_000]]]);
    }

    private function decide(User $by, PurchaseOrder $order, bool $yes = true): void
    {
        $approvals = app(ApprovalService::class);
        $request = $approvals->latestFor($order);
        $yes ? $approvals->approve($by, $request) : $approvals->reject($by, $request, 'Too much');
    }

    private function ordered(array $over = []): PurchaseOrder
    {
        return $this->orders()->place($this->owner, $this->orders()->submit($this->owner, $this->ask($this->owner, $over + ['party_id' => $this->supplier->id])), []);
    }

    private function form(array $over = []): array
    {
        return $over + ['title' => 'Cups', 'reason' => 'We run out on Fridays', 'lines' => [['description' => 'Paper cups', 'quantity' => '2.5', 'unit_price' => '19.99'], ['description' => '', 'quantity' => '1', 'unit_price' => '']]];
    }

    private function refused(callable $do, string $reason): void
    {
        try {
            $do();
            $this->fail('It should have been refused.');
        } catch (PurchasesException|ControlsViolation $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    public function test_while_it_is_off_nothing_shows_it_exists(): void
    {
        $order = $this->ordered();
        config(['purchases.orders.enabled' => false]);

        foreach ([route('purchases.orders.index'), route('purchases.orders.create'), route('purchases.orders.show', $order), route('purchases.orders.pdf', $order)] as $url) {
            $this->as($this->owner)->get($url)->assertNotFound();
        }
        $this->as($this->owner)->post(route('purchases.orders.store'), $this->form())->assertNotFound();
        $this->as($this->owner)->get(route('purchases.bills.index'))->assertOk()->assertDontSee('purchases/orders');
        $this->as($this->owner)->get(route('controls.policies.index'))->assertOk()->assertDontSee('urchase request');
        $this->as($this->owner)->get(route('controls.members.index'))->assertOk()->assertDontSee(Capability::RequestPurchase->label())->assertDontSee(Capability::ApprovePurchase->label());
        $this->as($this->owner)->get(route('search.suggest', ['q' => 'Grinder']))->assertOk()->assertDontSee('PO-2026');
        $this->assertNotContains(ApprovalSubject::Purchase, ApprovalSubject::enforcedCases());
        $this->refused(fn () => $this->policy('purchase'), 'invalid');
        $this->refused(fn () => app(ApprovalPolicies::class)->applyPreset($this->owner, $this->ctx, 'approver_purchases', null, 'ZAR'), 'invalid');
    }

    public function test_while_it_is_on_it_is_found_in_the_menu_the_rules_and_the_search(): void
    {
        $this->ordered();

        $this->as($this->owner)->get(route('purchases.bills.index'))->assertSee('purchases/orders');
        $this->as($this->owner)->get(route('controls.policies.index'))->assertSee('purchase request');
        $this->as($this->owner)->get(route('search.suggest', ['q' => 'Grinder']))->assertSee('PO-2026-00001');
        app(ApprovalPolicies::class)->applyPreset($this->owner, $this->ctx, 'approver_purchases', null, 'ZAR');
        $this->assertTrue(ApprovalService::requiresApproval('purchase', 600_000, 'ZAR', $this->ctx));
    }

    public function test_the_server_works_out_the_amounts_and_empty_lines_are_dropped(): void
    {
        $this->as($this->owner)->post(route('purchases.orders.store'), $this->form())->assertSessionHasNoErrors()->assertRedirect();

        $order = PurchaseOrder::query()->forContext($this->ctx)->sole();
        $this->assertSame([4998, 4998, 'draft', 1], [$order->total_cents, $order->base_total_cents, $order->status, $order->lines()->count()]);
        $this->assertSame($this->owner->id, $order->created_by);
    }

    public function test_the_same_form_sent_twice_makes_one_request(): void
    {
        $form = $this->form(['client_token' => 'abc']);
        $this->as($this->owner)->post(route('purchases.orders.store'), $form);
        $this->as($this->owner)->post(route('purchases.orders.store'), $form);

        $this->assertSame(1, PurchaseOrder::query()->forContext($this->ctx)->count());
    }

    public function test_a_line_too_large_to_add_up_is_refused(): void
    {
        $this->refused(fn () => $this->ask($this->owner, ['lines' => [['description' => 'x', 'quantity' => '99999999', 'unit_price_cents' => PHP_INT_MAX]]]), 'line');
        $this->refused(fn () => $this->ask($this->owner, ['lines' => []]), 'empty');
    }

    public function test_a_stale_form_does_not_overwrite_a_newer_one(): void
    {
        $order = $this->ask($this->owner);
        $this->orders()->saveDraft($this->ctx, $this->owner, $this->form(['expected_version' => 1, 'lines' => [['description' => 'New', 'quantity' => '1', 'unit_price_cents' => 5]]]), $order);
        $this->refused(fn () => $this->orders()->saveDraft($this->ctx, $this->owner, $this->form(['expected_version' => 1, 'lines' => [['description' => 'Old', 'quantity' => '1', 'unit_price_cents' => 5]]]), $order), 'stale');
        $this->assertSame('New', LedgerContext::run($this->ctx, fn () => $order->lines()->sole()->description));
    }

    public function test_someone_who_does_not_enter_bills_always_waits_for_an_approver_even_with_no_rule(): void
    {
        $viewer = $this->member('viewer');
        $order = $this->orders()->submit($viewer, $this->ask($viewer));

        $this->assertSame('awaiting_approval', $order->status);
        $this->decide($this->member('approver'), $order);
        $this->assertSame('approved', $order->fresh()->status);
        $this->assertNull($order->fresh()->number);
    }

    public function test_a_bookkeeper_under_the_rule_needs_no_approval_and_over_it_does(): void
    {
        $this->policy('purchase', 300_001);
        $keeper = $this->member('bookkeeper');

        $this->assertSame('approved', $this->orders()->submit($keeper, $this->ask($keeper))->status);
        $over = $this->ask($keeper, ['lines' => [['description' => 'x', 'quantity' => '1', 'unit_price_cents' => 300_002]]]);
        $this->assertSame('awaiting_approval', $this->orders()->submit($keeper, $over)->status);
    }

    public function test_the_person_who_asked_cannot_approve_it_nor_can_the_one_who_sent_it_on(): void
    {
        $this->policy('purchase', 1);
        $approver = $this->member('approver');
        $own = $this->orders()->submit($approver, $this->ask($approver));
        $this->refused(fn () => $this->decide($approver, $own), 'separation_of_duties');

        // Someone else sends the approver's own request on: they still wrote it.
        $sentOn = $this->orders()->submit($this->owner, $this->ask($approver));
        $this->refused(fn () => $this->decide($approver, $sentOn), 'separation_of_duties');
        $this->assertSame('awaiting_approval', $sentOn->fresh()->status);
    }

    public function test_a_rejection_comes_back_to_the_draft_with_the_reason_and_can_be_sent_again(): void
    {
        $viewer = $this->member('viewer');
        $order = $this->orders()->submit($viewer, $this->ask($viewer));
        $this->decide($this->owner, $order, false);

        $this->assertSame(['draft', 'Too much'], [$order->fresh()->status, $order->fresh()->rejection_reason]);
        $this->as($viewer)->get(route('purchases.orders.show', $order))->assertOk()->assertSee('Too much');
        $again = $this->orders()->submit($viewer, $order->fresh());
        $this->assertSame(['awaiting_approval', null], [$again->status, $again->rejection_reason]);
    }

    public function test_an_approval_cannot_be_carried_over_to_other_goods_at_the_same_price(): void
    {
        $viewer = $this->member('viewer');
        $order = $this->orders()->submit($viewer, $this->ask($viewer));
        $this->decide($this->owner, $order);

        $this->refused(fn () => $this->orders()->withdraw($this->owner, $order), 'bad_state');
        $this->refused(fn () => $this->ask($viewer, ['lines' => [['description' => 'Something else', 'quantity' => '2', 'unit_price_cents' => 150_000]]]) && $this->orders()->saveDraft($this->ctx, $viewer, $this->form(['lines' => [['description' => 'Something else', 'quantity' => '2', 'unit_price_cents' => 150_000]]]), $order), 'bad_state');
        $this->as($viewer)->put(route('purchases.orders.update', $order), $this->form())->assertForbidden();
    }

    public function test_taking_a_waiting_request_back_cancels_the_question_and_the_approval_asks_again(): void
    {
        $viewer = $this->member('viewer');
        $order = $this->orders()->submit($viewer, $this->ask($viewer));
        $this->as($viewer)->post(route('purchases.orders.withdraw', $order))->assertSessionHasNoErrors();

        $this->assertSame('draft', $order->fresh()->status);
        $this->assertSame('cancelled', app(ApprovalService::class)->latestFor($order)->status);
        $this->orders()->submit($viewer, $order->fresh());
        $this->assertSame(2, ApprovalRequest::query()->forContext($this->ctx)->count());
    }

    public function test_an_order_gets_one_number_and_keeps_the_details_of_that_day(): void
    {
        $approved = $this->orders()->submit($this->owner, $this->ask($this->owner));
        $this->assertSame('approved', $approved->status);

        $this->as($this->owner)->post(route('purchases.orders.place', $approved), ['party_id' => $this->supplier->id, 'expected_on' => '2026-11-20', 'delivery_address' => "1 Main Rd\nCape Town"])->assertSessionHasNoErrors();
        $this->as($this->owner)->post(route('purchases.orders.place', $approved), ['party_id' => $this->supplier->id]);
        $order = $approved->fresh();
        $this->assertSame(['PO-2026-00001', 'ordered', '2026-11-20'], [$order->number, $order->status, $order->expected_on->toDateString()]);
        $this->assertSame('PO-2026-00002', $this->ordered()->number);

        $this->supplier->update(['name' => 'Renamed', 'legal_name' => 'Renamed']);
        $html = app(PurchaseOrderRenderer::class)->html($order);
        $this->assertStringContainsString('Acme Supplies', $html);
        $this->assertStringContainsString('Roastery (Pty) Ltd', $html);
        $this->assertStringNotContainsString('The old one broke', $html); // the reason is the business's own
        $pdf = $this->as($this->owner)->get(route('purchases.orders.pdf', $order))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
    }

    public function test_an_order_goes_to_the_supplier_it_was_approved_for(): void
    {
        $other = $this->supplier->replicate()->fill(['name' => 'Someone Else', 'tax_number' => null]);
        $other->save();
        $approved = $this->orders()->submit($this->owner, $this->ask($this->owner, ['party_id' => $this->supplier->id]));

        $this->refused(fn () => $this->orders()->place($this->owner, $approved, ['party_id' => $other->id]), 'supplier_changed');
        $open = $this->orders()->submit($this->owner, $this->ask($this->owner));
        $this->refused(fn () => $this->orders()->place($this->owner, $open, []), 'bad_supplier');
        $this->assertNull($open->fresh()->number);
    }

    public function test_an_order_is_never_edited_only_closed_or_cancelled_with_a_reason(): void
    {
        $order = $this->ordered();
        $this->as($this->owner)->get(route('purchases.orders.edit', $order))->assertForbidden();
        $this->as($this->owner)->delete(route('purchases.orders.destroy', $order))->assertForbidden();
        $this->as($this->owner)->post(route('purchases.orders.close', $order), [])->assertSessionHasErrors('close_reason');
        $this->as($this->owner)->post(route('purchases.orders.close', $order), ['close_reason' => 'It all came'])->assertSessionHasNoErrors();
        $this->assertSame(['closed', 'It all came', $this->owner->id], [$order->fresh()->status, $order->fresh()->ended_reason, $order->fresh()->ended_by]);
        $this->refused(fn () => $this->orders()->cancel($this->owner, $order, 'x'), 'bad_state');

        $cancelled = $this->orders()->cancel($this->owner, $this->ordered(), 'Found it cheaper');
        $this->assertStringContainsString('CANCELLED', app(PurchaseOrderRenderer::class)->html($cancelled));
        $this->as($this->owner)->get(route('purchases.orders.show', $cancelled))->assertOk()->assertSee('Found it cheaper');
    }

    public function test_what_each_role_may_do(): void
    {
        $viewer = $this->member('viewer');
        $other = $this->member('viewer');
        $keeper = $this->member('bookkeeper');
        $own = $this->ask($viewer);

        $this->as($other)->get(route('purchases.orders.show', $own))->assertOk()->assertDontSee('Send the request');
        $this->as($other)->put(route('purchases.orders.update', $own), $this->form())->assertForbidden();
        $this->as($other)->post(route('purchases.orders.submit', $own))->assertForbidden();
        $this->as($viewer)->put(route('purchases.orders.update', $own), $this->form(['title' => 'By the viewer', 'version' => $own->fresh()->version]))->assertRedirect();
        $this->assertSame('By the viewer', $own->fresh()->title);
        $this->as($keeper)->put(route('purchases.orders.update', $own), $this->form(['title' => 'By the bookkeeper', 'version' => $own->fresh()->version]))->assertRedirect();
        $this->assertSame('By the bookkeeper', $own->fresh()->title);

        // With no rule, the person who sends it on decides whether an approver is needed: the owner could have asked for it alone.
        $approved = $this->orders()->submit($this->owner, $own->fresh());
        $this->assertSame('approved', $approved->status);
        $this->as($viewer)->post(route('purchases.orders.place', $approved), ['party_id' => $this->supplier->id])->assertForbidden();
        $this->as($this->member('approver'))->post(route('purchases.orders.place', $approved), ['party_id' => $this->supplier->id])->assertForbidden();
        $this->as($other)->post(route('purchases.orders.cancel', $approved), ['cancel_reason' => 'x'])->assertForbidden();
        $this->assertSame('approved', $approved->fresh()->status);
        $this->as($keeper)->post(route('purchases.orders.place', $approved), ['party_id' => $this->supplier->id])->assertRedirect();
        $this->assertSame(['ordered', $keeper->id], [$approved->fresh()->status, $approved->fresh()->ordered_by]);
        $this->as($viewer)->post(route('purchases.orders.cancel', $approved), ['cancel_reason' => 'x'])->assertForbidden();
        $this->as($viewer)->post(route('purchases.orders.send', $approved), ['to' => 'a@example.test'])->assertForbidden();

        $member = $this->memberOf($this->company, 'member')->fresh();
        $this->as($member)->get(route('purchases.orders.index'))->assertForbidden();
        $this->as($member)->get(route('purchases.orders.create'))->assertForbidden();
    }

    public function test_without_working_email_the_page_offers_the_pdf_and_never_says_it_was_sent(): void
    {
        config(['mail.default' => 'log']);
        $order = $this->ordered();
        Queue::fake();

        $this->as($this->owner)->get(route('purchases.orders.show', $order))->assertOk()
            ->assertSee('Download the order')->assertDontSee('Email the order');
        $this->as($this->owner)->post(route('purchases.orders.send', $order), ['to' => 'acme@example.test'])->assertSessionHasErrors('purchases');

        Queue::assertNothingPushed();
        $this->assertNull($order->fresh()->send_requested_at);
    }

    public function test_the_order_is_emailed_with_its_pdf_and_marked_sent_only_then(): void
    {
        Mail::fake();
        app(SalesProfiles::class)->save($this->ctx, ['trading_name' => 'Roastery', 'email' => 'orders@roastery.test']);
        $order = $this->ordered();

        Queue::fake();
        $this->as($this->owner)->post(route('purchases.orders.send', $order), ['to' => 'acme@example.test', 'message' => 'Morning'])->assertSessionHasNoErrors();
        Queue::assertPushed(SendPurchaseOrder::class, 1);
        $this->assertNull($order->fresh()->sent_at);
        $this->refused(fn () => $this->orders()->send($order, 'acme@example.test', null), 'sending');

        (new SendPurchaseOrder($order->id, null, $this->company->id, 'Morning'))->handle(app(PurchaseOrderRenderer::class));
        (new SendPurchaseOrder($order->id, null, $this->company->id, 'Morning'))->handle(app(PurchaseOrderRenderer::class));
        Mail::assertSent(PurchaseOrderMail::class, 1);
        Mail::assertSent(PurchaseOrderMail::class, fn (PurchaseOrderMail $m) => $m->hasTo('acme@example.test') && $m->replyToAddress === 'orders@roastery.test' && str_starts_with($m->pdf, '%PDF')
            && str_contains($m->render(), 'ZAR 3,000.00') && str_contains($m->render(), 'Morning') && ! str_contains($m->render(), 'The old one broke'));
        $this->assertNotNull($order->fresh()->sent_at);
    }

    public function test_an_order_cancelled_while_its_email_waited_is_not_sent_and_a_failure_is_said_plainly(): void
    {
        Mail::fake();
        Queue::fake();
        $order = $this->ordered();
        $this->refused(fn () => $this->orders()->send($order, 'acme@example.test', null), 'no_reply_address');
        $this->as($this->owner)->get(route('purchases.orders.show', $order))->assertSee('Add it to the business profile')->assertDontSee('Email the order');

        app(SalesProfiles::class)->save($this->ctx, ['trading_name' => 'Roastery', 'email' => 'orders@roastery.test']);
        $order = $this->orders()->send($order, 'acme@example.test', null);
        $this->orders()->cancel($this->owner, $order, 'No longer needed');
        (new SendPurchaseOrder($order->id, null, $this->company->id, null))->handle(app(PurchaseOrderRenderer::class));
        Mail::assertNothingSent();
        $this->assertNotNull($order->fresh()->send_error);

        $second = $this->orders()->send($this->ordered(), 'acme@example.test', null);
        (new SendPurchaseOrder($second->id, null, $this->company->id, null))->failed(new \RuntimeException('smtp password wrong'));
        $this->assertStringNotContainsString('smtp', $second->fresh()->send_error);
        $this->as($this->owner)->get(route('purchases.orders.show', $second))->assertSee('Nothing was sent.');
    }

    public function test_nothing_is_posted_to_the_books_and_accounting_need_not_be_on(): void
    {
        $count = fn () => DB::table('journal_entries')->count();
        $before = $count();
        $order = $this->ordered();
        $this->orders()->close($this->owner, $order, 'Done');
        $this->assertSame($before, $count());

        $plain = $this->company($this->owner, 'No Books');
        $ctx = LedgerContext::company($plain);
        $asked = $this->orders()->submit($this->owner->fresh(), $this->orders()->saveDraft($ctx, $this->owner->fresh(), ['title' => 'x', 'reason' => 'y', 'lines' => [['description' => 'x', 'quantity' => '1', 'unit_price_cents' => 100]]]));
        $this->assertSame('approved', $asked->status);
    }

    public function test_an_amount_in_another_currency_is_weighed_in_the_businesss_own(): void
    {
        $this->rate('USD', 'ZAR', '18.00');
        $this->policy('purchase', 100_000);
        $order = $this->orders()->submit($this->owner, $this->ask($this->owner, ['currency' => 'USD', 'lines' => [['description' => 'x', 'quantity' => '1', 'unit_price_cents' => 6_000]]]));

        $this->assertSame([6_000, 108_000, 'awaiting_approval'], [$order->total_cents, $order->base_total_cents, $order->status]);
        $this->as($this->owner)->get(route('purchases.orders.show', $order))->assertOk();
    }

    public function test_a_copy_starts_a_new_request_and_every_page_opens(): void
    {
        $order = $this->ordered();
        $this->as($this->owner)->get(route('purchases.orders.create', ['from' => $order->id]))->assertOk()->assertSee('The old one broke')->assertSee('1500.00');
        $this->as($this->owner)->get(route('purchases.orders.create'))->assertOk();
        $this->as($this->owner)->get(route('purchases.orders.edit', $this->ask($this->owner)))->assertOk();
        $this->as($this->owner)->get(route('purchases.orders.index', ['q' => 'acme', 'status' => 'ordered', 'mine' => 1]))->assertOk()->assertSee('PO-2026-00001');
        $waiting = $this->ask($viewer = $this->member('viewer'));
        $this->orders()->submit($viewer, $waiting);
        $this->as($this->owner)->get(route('controls.approvals.index'))->assertOk()->assertSee(route('purchases.orders.show', $waiting));
    }

    public function test_the_approval_label_carries_no_typed_words(): void
    {
        $viewer = $this->member('viewer');
        $order = $this->orders()->submit($viewer, $this->ask($viewer, ['title' => 'Secret project']));
        $this->assertStringNotContainsString('Secret', app(ApprovalService::class)->latestFor($order)->label);
    }

    public function test_save_and_send_on_makes_one_request_and_one_question_however_often_it_is_pressed(): void
    {
        $viewer = $this->member('viewer');
        $form = $this->form(['submit_now' => '1', 'client_token' => 'one-press']);
        $this->as($viewer)->post(route('purchases.orders.store'), $form)->assertRedirect();
        $this->as($viewer)->post(route('purchases.orders.store'), $form)->assertRedirect();

        $order = PurchaseOrder::query()->forContext($this->ctx)->sole();
        $this->assertSame(['awaiting_approval', $viewer->id], [$order->status, $order->submitted_by]);
        $this->assertSame(1, ApprovalRequest::query()->forContext($this->ctx)->count());
    }

    public function test_the_person_who_asked_sends_their_own_draft_on_from_its_page(): void
    {
        $viewer = $this->member('viewer');
        $order = $this->ask($viewer);
        $this->as($viewer)->post(route('purchases.orders.submit', $order))->assertRedirect(route('purchases.orders.show', $order));

        $this->assertSame('awaiting_approval', $order->fresh()->status);
    }

    public function test_the_form_carries_the_version_so_an_old_tab_cannot_overwrite(): void
    {
        $order = $this->ask($this->owner);
        $old = $order->fresh()->version;
        $this->as($this->owner)->get(route('purchases.orders.edit', $order))->assertSee('name="version" value="'.$old.'"', false);
        $this->as($this->owner)->put(route('purchases.orders.update', $order), $this->form(['title' => 'First tab', 'version' => $old]))->assertSessionHasNoErrors();
        $this->as($this->owner)->put(route('purchases.orders.update', $order), $this->form(['title' => 'Old tab', 'version' => $old]))->assertSessionHasErrors();

        $this->assertSame('First tab', $order->fresh()->title);
    }

    public function test_typed_markup_is_shown_as_text_on_the_page_the_order_and_the_email(): void
    {
        $bad = '<script>alert(1)</script>';
        $approved = $this->orders()->submit($this->owner, $this->ask($this->owner, ['title' => $bad, 'reason' => $bad, 'party_id' => $this->supplier->id, 'lines' => [['description' => $bad, 'quantity' => '1', 'unit_price_cents' => 100]]]));
        $order = $this->orders()->place($this->owner, $approved, ['delivery_address' => "1 Main Rd\n".$bad, 'supplier_note' => $bad]);
        $renderer = app(PurchaseOrderRenderer::class);
        $mail = (new PurchaseOrderMail($order, 'Roastery '.$bad, $bad, '%PDF', 'order.pdf', null))->render();

        foreach ([(string) $this->as($this->owner)->get(route('purchases.orders.show', $order))->assertOk()->getContent(), $renderer->html($order), $mail] as $html) {
            $this->assertStringNotContainsString($bad, $html);
            $this->assertStringContainsString('&lt;script&gt;', $html);
        }
        $this->assertStringContainsString('1 Main Rd<br', $renderer->html($order));
    }
}
