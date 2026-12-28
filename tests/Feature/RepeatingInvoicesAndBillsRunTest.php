<?php

namespace Tests\Feature;

use App\Models\Purchases\Bill;
use App\Models\Sales\SalesDocument;
use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Repeating invoices and bills run again while the other jobs stay paused. */
class RepeatingInvoicesAndBillsRunTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_these_two_jobs_are_restarted(): void
    {
        config(['dot_cron.essential_only' => true]);
        $runs = collect(app(Schedule::class)->events())->filter(fn ($event) => EssentialCron::isEssential($event))->map(fn ($event) => (string) $event->command)->implode(' ');

        $this->assertStringContainsString('sales:run-recurring', $runs);
        $this->assertStringContainsString('finance:purchases:recurring-bills', $runs);
        foreach (['finance:generate-recurring-transactions', 'finance:generate-insights', 'finance:intel:scan', 'finance:reports:prune'] as $paused) {
            $this->assertStringNotContainsString($paused, $runs);
        }
    }

    public function test_with_nothing_set_up_the_first_run_creates_nothing_and_emails_nobody(): void
    {
        Mail::fake();
        $this->artisan('sales:run-recurring')->assertSuccessful();
        $this->artisan('finance:purchases:recurring-bills')->expectsOutputToContain('Created 0 draft bill(s).')->assertSuccessful();

        $this->assertSame(0, SalesDocument::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, Bill::query()->withoutGlobalScopes()->count());
        Mail::assertNothingSent();
    }
}
