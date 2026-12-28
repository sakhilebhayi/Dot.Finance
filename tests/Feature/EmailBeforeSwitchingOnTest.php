<?php

namespace Tests\Feature;

use App\Mail\FinanceNotificationMail;
use App\Mail\SalesDocumentMail;
use App\Mail\SalesReminderMail;
use App\Models\Intelligence\FinanceNotification;
use App\Models\Sales\SalesReminder;
use App\Services\Intelligence\FinanceNotifier;
use App\Services\Sales\InvoiceReminders;
use App\Services\Sales\Reminders;
use App\Services\Sales\SalesProfiles;
use App\Support\EssentialCron;
use App\Support\Ledger\LedgerContext;
use App\Support\OutgoingMail;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Jetstream\Http\Livewire\TeamMemberManager;
use Livewire\Livewire;
use Tests\Concerns\BuildsSales;
use Tests\TestCase;

/** What must be true before email is switched on in Dot.Finance (owner, 2026-12-28): nothing claims to be sent that was not, and replies reach the business. */
class EmailBeforeSwitchingOnTest extends TestCase
{
    use BuildsSales;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
        Mail::fake();
    }

    private function emailOff(): void
    {
        config(['mail.default' => 'log']);
    }

    private function forgetTheBusinessAddress(): void
    {
        LedgerContext::run($this->ledger, fn () => app(SalesProfiles::class)->save($this->ledger, ['email' => null]));
    }

    private function dueToday(): void
    {
        $today = CarbonImmutable::today()->toDateString();
        $this->issued(null, ['issue_date' => $today, 'due_date' => $today]);
    }

    private function reminders(): Reminders
    {
        return app(Reminders::class);
    }

    public function test_an_invoice_is_never_marked_sent_while_email_is_off(): void
    {
        $invoice = $this->issued();
        $this->emailOff();

        $this->actingAs($this->owner)->get(route('sales.documents.show', $invoice))->assertOk()
            ->assertSee(OutgoingMail::OFF)->assertDontSee('id="mail-to"', false);
        $this->post(route('sales.documents.send', $invoice), ['to' => 'ap@acme.test'])->assertSessionHasErrors('sales');

        $this->assertNull($invoice->refresh()->sent_at);
        Mail::assertNothingSent();
    }

    public function test_an_invoice_needs_the_business_address_before_it_can_be_emailed(): void
    {
        $invoice = $this->issued();
        $this->forgetTheBusinessAddress();

        $this->actingAs($this->owner)->get(route('sales.documents.show', $invoice))->assertOk()
            ->assertSee('Add it to the business profile')->assertDontSee('id="mail-to"', false);
        $this->post(route('sales.documents.send', $invoice), ['to' => 'ap@acme.test'])->assertSessionHasErrors('sales');
        Mail::assertNothingSent();

        LedgerContext::run($this->ledger, fn () => app(SalesProfiles::class)->save($this->ledger, ['email' => 'accounts@seller.test']));
        $this->get(route('sales.documents.show', $invoice))->assertSee('id="mail-to"', false);
        $this->post(route('sales.documents.send', $invoice), ['to' => 'ap@acme.test'])->assertSessionHasNoErrors();
        Mail::assertSent(SalesDocumentMail::class, fn (SalesDocumentMail $m) => $m->replyToAddress === 'accounts@seller.test');
    }

    public function test_emailing_documents_is_limited_to_twenty_a_minute(): void
    {
        $this->emailOff();
        $invoice = $this->issued();
        $this->actingAs($this->owner);
        for ($i = 0; $i < 20; $i++) {
            $this->post(route('sales.documents.send', $invoice), ['to' => 'ap@acme.test'])->assertRedirect();
        }
        $this->post(route('sales.documents.send', $invoice), ['to' => 'ap@acme.test'])->assertTooManyRequests();
    }

    public function test_reminders_wait_without_using_up_their_one_chance(): void
    {
        $this->dueToday();
        $mailer = config('mail.default');

        $this->emailOff();
        $this->assertSame(0, $this->reminders()->runFor($this->ledger)['due']);
        $this->assertSame(1, $this->reminders()->runFor($this->ledger, null, true)['due'], 'a dry run still counts');
        config(['mail.default' => $mailer]);
        $this->forgetTheBusinessAddress();
        $this->assertSame(0, $this->reminders()->runFor($this->ledger)['due']);
        $this->assertSame(0, SalesReminder::query()->forContext($this->ledger)->count());

        LedgerContext::run($this->ledger, fn () => app(SalesProfiles::class)->save($this->ledger, ['email' => 'accounts@seller.test']));
        $this->assertSame(1, $this->reminders()->runFor($this->ledger)['handed_to_mailer']);
        Mail::assertSent(SalesReminderMail::class, fn (SalesReminderMail $m) => $m->replyToAddress === 'accounts@seller.test' && str_contains($m->render(), 'Stop reminders from Seller'));
    }

    public function test_a_reminder_queued_before_email_was_switched_off_is_not_called_sent(): void
    {
        $this->dueToday();
        $this->reminders()->runFor($this->ledger);
        $row = SalesReminder::query()->forContext($this->ledger)->sole();
        $row->forceFill(['outcome' => 'queued'])->save();

        $this->emailOff();
        LedgerContext::run($this->ledger, fn () => $this->reminders()->deliver($row->id));

        $this->assertSame('failed', $row->fresh()->outcome);
    }

    public function test_the_assistant_says_why_it_cannot_remind_a_customer(): void
    {
        $this->assertNull(app(InvoiceReminders::class)->blockedBecause($this->ledger));
        $this->emailOff();
        $this->assertStringContainsString(OutgoingMail::OFF, (string) app(InvoiceReminders::class)->blockedBecause($this->ledger));
    }

    public function test_reminders_cannot_be_switched_on_without_the_business_address(): void
    {
        $settings = ['default_terms_days' => 30, 'quote_validity_days' => 30, 'reminder_before_days' => 3, 'reminder_after_days' => '7, 14', 'legal_name' => 'Seller (Pty) Ltd', 'vat_registered' => '1', 'vat_number' => '4123456789'];
        $this->actingAs($this->owner);

        $this->put(route('sales.profile.update'), $settings + ['reminders_enabled' => '1'])->assertSessionHasErrors('email');
        $this->put(route('sales.profile.update'), $settings)->assertSessionHasNoErrors();
        $this->put(route('sales.profile.update'), $settings + ['reminders_enabled' => '1', 'email' => 'accounts@seller.test'])->assertSessionHasNoErrors();
    }

    public function test_no_invitation_is_made_that_nobody_would_receive(): void
    {
        $this->emailOff();
        $this->actingAs($this->owner);

        Livewire::test(TeamMemberManager::class, ['team' => $this->owner->currentTeam])
            ->assertSee(OutgoingMail::OFF)
            ->set('addTeamMemberForm', ['email' => 'new@example.test', 'role' => 'admin'])->call('addTeamMember')
            ->assertHasErrors('email');

        $this->assertSame(0, $this->owner->currentTeam->teamInvitations()->count());
        Mail::assertNothingSent();
    }

    public function test_a_user_is_first_emailed_only_about_approvals_and_tax_deadlines(): void
    {
        $emailed = [];
        foreach (array_keys(FinanceNotification::KINDS) as $kind) {
            $note = app(FinanceNotifier::class)->send($this->ledger, $this->owner, $kind, 'Heads up', 'Something to read.', null, 'k-'.$kind);
            $this->assertNull($note->read_at, 'every kind still shows in the app');
            $note->fresh()->email_status === 'sent' ? $emailed[] = $kind : null;
        }

        $this->assertEqualsCanonicalizing(['approval_waiting', 'tax_deadline'], $emailed);
        Mail::assertSent(FinanceNotificationMail::class, 2);
    }

    public function test_a_notice_made_while_email_is_off_is_not_called_emailed(): void
    {
        $this->emailOff();
        $note = app(FinanceNotifier::class)->send($this->ledger, $this->owner, 'tax_deadline', 'Heads up', 'Something to read.', null, 'k1');

        $this->assertSame('skipped', $note->fresh()->email_status);
        $this->assertNull($note->fresh()->emailed_at);
    }

    public function test_failed_email_is_tried_again_while_other_jobs_stay_paused(): void
    {
        config(['dot_cron.essential_only' => true]);
        $this->assertFalse(EssentialCron::isPaused('finance:mail:retry'));
        $this->assertTrue(EssentialCron::isPaused('finance:generate-recurring-transactions'));
    }
}
