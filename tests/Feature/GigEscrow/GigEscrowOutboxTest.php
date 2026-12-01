<?php

namespace Tests\Feature\GigEscrow;

use App\Models\GigEscrow\GigEscrowOutboxEvent;
use App\Services\GigEscrow\GigEscrowOutbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsGigEscrow;
use Tests\TestCase;

class GigEscrowOutboxTest extends TestCase
{
    use BuildsGigEscrow;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGigEscrow();
    }

    public function test_an_event_infodot_could_not_take_waits_with_backoff_and_the_command_delivers_it_later(): void
    {
        $this->infodotAnswer = 500;
        $this->paidCharge();

        $event = GigEscrowOutboxEvent::query()->sole();
        $this->assertSame('pending', $event->status);
        $this->assertSame(1, $event->attempts);
        $this->assertSame(500, $event->last_http_status);
        $this->assertTrue($event->next_attempt_at->isFuture());

        // Not due yet: the command leaves it alone.
        $this->artisan('gig-escrow:flush-outbox')->assertSuccessful();
        $this->assertSame(1, $event->fresh()->attempts);

        $this->infodotAnswer = 200;
        $this->travel(31)->seconds();
        $this->artisan('gig-escrow:flush-outbox')->assertSuccessful();

        $event->refresh();
        $this->assertSame('sent', $event->status);
        $this->assertSame(2, $event->attempts);
    }

    public function test_an_unreachable_infodot_is_retried_until_the_attempt_limit_then_the_row_is_dead_but_kept(): void
    {
        $this->infodotAnswer = 'down';
        $this->paidCharge();
        $outbox = app(GigEscrowOutbox::class);

        $event = GigEscrowOutboxEvent::query()->sole();
        $this->assertSame('pending', $event->status);

        foreach ([1, 2] as $_) {
            $this->travel(1)->hours();
            $outbox->sweep();
        }

        $event->refresh();
        $this->assertSame('dead', $event->status);
        $this->assertSame(3, $event->attempts);
        $this->artisan('gig-escrow:flush-outbox --status')->assertFailed();

        $this->infodotAnswer = 200;
        $this->artisan('gig-escrow:flush-outbox --requeue')->assertSuccessful();
        $this->assertSame('sent', $event->fresh()->status);
    }

    public function test_a_refused_event_is_parked_as_rejected_not_hammered(): void
    {
        $this->infodotAnswer = 422;
        $this->paidCharge();

        $event = GigEscrowOutboxEvent::query()->sole();
        $this->assertSame('rejected', $event->status);
        $this->assertNull($event->next_attempt_at);
        $this->artisan('gig-escrow:flush-outbox')->assertFailed();
    }

    public function test_an_unconfigured_event_url_keeps_the_row_pending_and_sends_nothing(): void
    {
        config(['gig_escrow.events.url' => '']);
        $this->paidCharge();

        $event = GigEscrowOutboxEvent::query()->sole();
        $this->assertSame('pending', $event->status);
        $this->assertSame('events not configured', $event->last_error);
    }
}
