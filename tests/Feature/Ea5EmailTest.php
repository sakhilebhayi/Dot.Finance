<?php

namespace Tests\Feature;

use App\Jobs\SendTrackedMail;
use App\Mail\SalesReminderMail;
use App\Models\Sales\SalesDocument;
use App\Models\Shared\Party;
use App\Services\Sales\Reminders;
use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** EA-5: email and notifications: queued, retried, tracked, with an opt-out and an honest "paused" notice. */
class Ea5EmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_tracked_mail_job_retries_with_a_growing_wait(): void
    {
        $job = new SendTrackedMail('reminder', 1, 5, null);

        $this->assertSame(4, $job->tries);
        $this->assertSame([60, 300, 900], $job->backoff());
    }

    public function test_the_unsubscribe_link_is_signed_asks_on_get_and_only_acts_on_post(): void
    {
        $party = Party::factory()->create(['email' => 'customer@example.test']);
        $url = app(Reminders::class)->unsubscribeUrl($party);

        $this->get($url)->assertOk()->assertSee('Stop reminders');
        $this->assertFalse((bool) app(Reminders::class)->optedOut($party));

        // No signature, or a changed one, is a plain 404 (never a 403 that confirms the customer exists).
        $this->get(route('reminders.unsubscribe', ['party' => $party->id]))->assertNotFound();
        $this->post(route('reminders.unsubscribe', ['party' => $party->id]))->assertNotFound();
        $this->post($url.'0')->assertNotFound();

        $this->post($url)->assertOk()->assertSee('Done');
        $this->assertTrue((bool) app(Reminders::class)->optedOut($party->fresh()));
    }

    public function test_the_reminder_mail_carries_a_one_click_unsubscribe_header(): void
    {
        $headers = (new SalesReminderMail(new SalesDocument, 'on_due', 0, 1000, 'Acme', null, null, null, 'https://example.test/u'))->headers();

        $this->assertSame('<https://example.test/u>', $headers->text['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $headers->text['List-Unsubscribe-Post']);
    }

    public function test_the_paused_notice_follows_the_essential_cron_order(): void
    {
        config(['dot_cron.essential_only' => true]);
        $this->assertTrue(EssentialCron::isPaused('finance:generate-recurring-transactions'));
        $this->assertFalse(EssentialCron::isPaused('sales:send-reminders'), 'an essential job is not paused');
        $this->assertNotEmpty(config('dot_cron.essential'), 'the essential list is never empty');

        config(['dot_cron.essential_only' => false]);
        $this->assertFalse(EssentialCron::isPaused('finance:generate-recurring-transactions'));
    }

    public function test_the_retry_command_and_the_prune_job_are_scheduled(): void
    {
        $commands = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->command)->implode(' ');

        $this->assertStringContainsString('finance:mail:retry', $commands);
        $this->assertStringContainsString('finance:reports:prune-exports', $commands);
        $this->artisan('finance:mail:retry')->assertExitCode(0);
    }
}
