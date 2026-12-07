<?php

namespace Dot\Connect\Tests\Feature;

use Dot\Connect\Events\ConnectEventReceived;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Tests\DotConnectTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

class EventsTest extends DotConnectTestCase
{
    /** @var list<ConnectEventReceived> */
    private array $heard = [];

    protected function setUp(): void
    {
        parent::setUp();

        Event::listen(ConnectEventReceived::class, function (ConnectEventReceived $event) {
            $this->heard[] = $event;
        });
    }

    /** @param  array<string, mixed>  $with */
    private function change(array $with = []): array
    {
        return $with + [
            'id' => (string) Str::uuid(), 'type' => 'member.added', 'version' => 1, 'sequence' => 1_800_000_000_000_000,
            'company_uuid' => 'co-1', 'person_uuid' => 'person-1', 'occurred_at' => now()->toIso8601String(), 'data' => ['role' => 'editor'],
        ];
    }

    /** @param  array<string, mixed>  $event */
    private function deliver(array $event, array $claims = [])
    {
        return $this->withPass($claims)->postJson('/api/connect/v1/events', $event);
    }

    public function test_a_change_from_infodot_is_recorded_and_handed_to_the_platform(): void
    {
        $event = $this->change();

        $this->deliver($event)->assertOk()->assertExactJson(['status' => 'accepted']);

        $this->assertCount(1, $this->heard);
        $this->assertSame([$event['id'], 'member.added', 'co-1', 'person-1', ['role' => 'editor']], [$this->heard[0]->id, $this->heard[0]->type, $this->heard[0]->companyUuid, $this->heard[0]->personUuid, $this->heard[0]->data]);
        $this->assertSame(1, DB::table('dotconnect_events')->where('event_id', $event['id'])->where('applied', true)->count());
    }

    public function test_the_same_change_sent_again_is_acknowledged_and_ignored(): void
    {
        $event = $this->change();

        $this->deliver($event)->assertOk();
        $this->deliver($event)->assertOk()->assertExactJson(['status' => 'duplicate']);

        $this->assertCount(1, $this->heard);
        $this->assertSame(1, DB::table('dotconnect_events')->count());
    }

    public function test_a_change_older_than_one_already_applied_for_the_same_person_and_company_is_ignored(): void
    {
        $this->deliver($this->change(['type' => 'member.removed', 'sequence' => 200]))->assertOk()->assertExactJson(['status' => 'accepted']);
        $this->deliver($this->change(['type' => 'member.added', 'sequence' => 100]))->assertOk()->assertExactJson(['status' => 'stale']);

        $this->assertSame(['member.removed'], array_map(fn ($e) => $e->type, $this->heard));

        // Another person, another company and another kind of change each keep their own order.
        $this->deliver($this->change(['person_uuid' => 'person-2', 'sequence' => 100]))->assertExactJson(['status' => 'accepted']);
        $this->deliver($this->change(['company_uuid' => 'co-2', 'sequence' => 100]))->assertExactJson(['status' => 'accepted']);
        $this->deliver($this->change(['type' => 'company.updated', 'person_uuid' => null, 'sequence' => 100]))->assertExactJson(['status' => 'accepted']);
    }

    public function test_when_the_platform_fails_to_apply_a_change_nothing_is_recorded_so_infodot_sends_it_again(): void
    {
        $fail = true;
        Event::listen(ConnectEventReceived::class, function () use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('the platform could not apply it');
            }
        });

        $event = $this->change();

        $this->deliver($event)->assertStatus(500);
        $this->assertSame(0, DB::table('dotconnect_events')->count());

        $fail = false;
        $this->deliver($event)->assertOk()->assertExactJson(['status' => 'accepted']);
    }

    public function test_only_infodot_itself_may_deliver(): void
    {
        $this->deliver($this->change(), ['azp' => 'sheet'])->assertStatus(403);
        $this->deliver($this->change(), ['azp' => 'infodot', 'scope' => 'summary.read'])->assertStatus(403);
        $this->deliver($this->change(), ['azp' => 'infodot', 'sub' => 'person-1', 'use' => 'on_behalf', 'company' => 'co-1'])->assertStatus(403);
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer files-test-secret'])->postJson('/api/connect/v1/events', $this->change())->assertStatus(401);

        $this->assertSame([], $this->heard);
        $this->assertSame(0, DB::table('dotconnect_events')->count());
    }

    public function test_a_malformed_change_is_refused_and_names_the_fields(): void
    {
        $this->deliver(['type' => 'DROP TABLE', 'sequence' => 'soon'])->assertStatus(422)->assertJsonPath('error', 'invalid_event')
            ->assertJsonPath('fields', ['id', 'type', 'version', 'sequence', 'occurred_at']);

        $this->assertSame([], $this->heard);
    }

    public function test_a_change_about_a_person_drops_what_is_held_for_them(): void
    {
        $this->hub->person('person-1');
        $context = app(PersonContext::class);

        $this->assertTrue($context->mayWorkIn('person-1', 'co-1'));
        $this->hub->person('person-1', 'co-1', false);
        $this->assertTrue($context->mayWorkIn('person-1', 'co-1'), 'still the copy');

        $this->deliver($this->change(['type' => 'member.removed']))->assertOk();

        $this->assertFalse($context->mayWorkIn('person-1', 'co-1'));
    }

    public function test_receiving_can_be_switched_off_on_its_own(): void
    {
        config(['dotconnect.events' => false]);

        $this->deliver($this->change())->assertNotFound();
        $this->withPass()->getJson('/api/connect/v1/health')->assertOk()->assertJsonPath('events', false);
    }
}
