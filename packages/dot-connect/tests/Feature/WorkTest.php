<?php

namespace Dot\Connect\Tests\Feature;

use Dot\Connect\Contracts\WorkReceiver;
use Dot\Connect\Jwt\Pass;
use Dot\Connect\Tests\DotConnectTestCase;
use Dot\Connect\Work\WorkOrder;
use Dot\Connect\Work\WorkReceipt;
use Dot\Connect\Work\WorkRefused;
use Dot\Connect\Work\WorkUpdates;

/**
 * Contract 0.4: InfoDot hands a platform one piece of work for a person, asking twice makes nothing new, the platform's own
 * refusal reaches InfoDot as a reason, and a platform reports changes back.
 */
class WorkTest extends DotConnectTestCase
{
    private const FROM_INFODOT = ['azp' => 'infodot', 'sub' => 'person-1', 'use' => 'on_behalf', 'company' => 'co-1', 'role' => 'editor', 'scope' => 'work.create'];

    private const ORDER = ['source' => 'infodot:process-step:3f1e2d', 'title' => 'Send the welcome letter', 'instructions' => 'Use the template.', 'assignee' => 'person-2',
        'due_on' => '2026-12-10', 'checklist' => ['Print it', ' ', 'Post it'], 'link' => 'https://infodot.test/runs/1', 'context' => 'Taking on a new client'];

    /** @var list<WorkOrder> */
    private array $made = [];

    private function receiver(?string $refuse = null): void
    {
        $test = $this;
        $this->app->instance(WorkReceiver::class, new class($test, $refuse) implements WorkReceiver
        {
            public function __construct(private WorkTest $test, private ?string $refuse) {}

            public function create(WorkOrder $order, Pass $pass): WorkReceipt
            {
                if ($this->refuse !== null) {
                    throw new WorkRefused($this->refuse);
                }

                $this->test->record($order);

                return new WorkReceipt('task-'.substr(md5($order->source), 0, 6), WorkReceipt::OPEN, 'https://files.test/tasks/1');
            }

            public function status(string $companyUuid, array $sources): array
            {
                return $companyUuid === 'co-1' ? ['infodot:process-step:3f1e2d' => new WorkReceipt('task-1', WorkReceipt::DONE, null, 'person-2', '2026-12-09T10:00:00+00:00')] : [];
            }
        });
    }

    public function record(WorkOrder $order): void
    {
        $this->made[] = $order;
    }

    public function test_a_platform_that_takes_no_work_answers_501(): void
    {
        $this->withPass(self::FROM_INFODOT)->postJson('/api/connect/v1/work', self::ORDER)->assertStatus(501)->assertExactJson(['error' => 'not_implemented']);
        $this->withPass()->getJson('/api/connect/v1/health')->assertJsonPath('offers.work', false);
    }

    public function test_work_is_made_for_the_person_and_company_in_the_pass(): void
    {
        $this->receiver();

        $this->withPass()->getJson('/api/connect/v1/health')->assertJsonPath('offers.work', true);
        $this->withPass(self::FROM_INFODOT)->postJson('/api/connect/v1/work', self::ORDER + ['company' => 'co-2'])
            ->assertCreated()->assertJson(['source' => 'infodot:process-step:3f1e2d', 'status' => 'open', 'url' => 'https://files.test/tasks/1'])->assertHeader('Cache-Control', 'no-store, private');

        $this->assertCount(1, $this->made);
        $order = $this->made[0];
        $this->assertSame('co-1', $order->companyUuid);
        $this->assertSame('person-1', $order->requestedBy);
        $this->assertSame('person-2', $order->assigneeUuid);
        $this->assertSame(['Print it', 'Post it'], $order->checklist);
        $this->assertSame('2026-12-10', $order->dueOn);
        $this->assertNull($order->kind);
    }

    public function test_a_kind_reaches_the_platform_and_a_badly_formed_one_is_refused(): void
    {
        $this->receiver();

        $this->withPass(self::FROM_INFODOT)->postJson('/api/connect/v1/work', self::ORDER + ['kind' => 'onboarding'])->assertCreated();
        $this->assertSame('onboarding', $this->made[0]->kind);

        $this->withPass(self::FROM_INFODOT)->postJson('/api/connect/v1/work', self::ORDER + ['kind' => 'On Boarding!'])
            ->assertStatus(422)->assertJson(['error' => 'invalid_request', 'fields' => ['kind']]);
        $this->assertCount(1, $this->made);
    }

    public function test_only_infodot_acting_for_a_person_with_the_scope_may_hand_out_work(): void
    {
        $this->receiver();

        $this->withPass(['scope' => 'work.create'])->postJson('/api/connect/v1/work', self::ORDER)->assertStatus(403);
        $this->withPass(['scope' => 'records.read'] + self::FROM_INFODOT)->postJson('/api/connect/v1/work', self::ORDER)->assertStatus(403);
        $this->withPass(['azp' => 'sheet'] + self::FROM_INFODOT)->postJson('/api/connect/v1/work', self::ORDER)->assertStatus(403)->assertExactJson(['error' => 'not_allowed']);
        $this->assertSame([], $this->made);
    }

    public function test_dot_brains_may_hand_out_work_under_its_own_sources_only(): void
    {
        $this->receiver();
        $fromBrains = ['azp' => 'brain'] + self::FROM_INFODOT;
        $source = 'brain:action:0b9a4c1e-7f2d-4e8a-9c3b-5d6e7f8a9b0c';

        $this->withPass($fromBrains)->postJson('/api/connect/v1/work', ['source' => $source] + self::ORDER)->assertCreated()->assertJsonPath('source', $source);
        $this->assertSame($source, $this->made[0]->source);

        // Brains cannot name InfoDot's work, InfoDot cannot name Brains', and Brains needs a person like InfoDot does.
        $this->withPass($fromBrains)->postJson('/api/connect/v1/work', self::ORDER)->assertStatus(422)->assertJson(['fields' => ['source']]);
        $this->withPass(self::FROM_INFODOT)->postJson('/api/connect/v1/work', ['source' => $source] + self::ORDER)->assertStatus(422);
        $this->withPass(['azp' => 'brain', 'scope' => 'work.create'])->postJson('/api/connect/v1/work', ['source' => $source] + self::ORDER)->assertStatus(403);
        $this->assertCount(1, $this->made);
    }

    public function test_work_from_brains_is_never_reported_to_infodot(): void
    {
        $this->assertSame(0, preg_match(WorkOrder::SOURCE_PATTERN, 'brain:action:0b9a4c1e-7f2d-4e8a-9c3b-5d6e7f8a9b0c'));
    }

    public function test_a_badly_formed_order_says_which_fields(): void
    {
        $this->receiver();

        $this->withPass(self::FROM_INFODOT)->postJson('/api/connect/v1/work', ['source' => 'somewhere else', 'title' => ''] + self::ORDER)
            ->assertStatus(422)->assertJson(['error' => 'invalid_request', 'fields' => ['source', 'title']]);
    }

    public function test_the_platforms_refusal_reaches_infodot_as_a_reason(): void
    {
        $this->receiver(WorkRefused::NOT_ALLOWED);

        $this->withPass(self::FROM_INFODOT)->postJson('/api/connect/v1/work', self::ORDER)->assertStatus(422)->assertExactJson(['error' => 'refused', 'reason' => 'not_allowed']);
    }

    public function test_status_is_for_infodot_alone_and_about_one_company(): void
    {
        $this->receiver();

        $ask = ['company' => 'co-1', 'sources' => ['infodot:process-step:3f1e2d', 'infodot:process-step:aaaa']];
        $this->withPass(['azp' => 'sheet', 'scope' => 'work.read'])->postJson('/api/connect/v1/work/status', $ask)->assertStatus(403);
        $this->withPass(['scope' => 'events.deliver'])->postJson('/api/connect/v1/work/status', $ask)->assertStatus(403);
        $this->withPass(['scope' => 'work.read'])->postJson('/api/connect/v1/work/status', $ask)
            ->assertOk()->assertExactJson(['work' => ['infodot:process-step:3f1e2d' => ['ref' => 'task-1', 'status' => 'done', 'url' => null, 'done_by' => 'person-2', 'done_at' => '2026-12-09T10:00:00+00:00']]]);
        $this->withPass(['scope' => 'work.read'])->postJson('/api/connect/v1/work/status', ['company' => 'co-2'] + $ask)->assertOk()->assertExactJson(['work' => []]);
    }

    public function test_a_change_is_reported_to_infodot_and_a_failure_never_breaks_the_caller(): void
    {
        $updates = app(WorkUpdates::class);

        $this->assertTrue($updates->tryReport('infodot:process-step:3f1e2d', new WorkReceipt('task-1', WorkReceipt::DONE, null, 'person-2')));
        $this->assertSame([['source' => 'infodot:process-step:3f1e2d', 'ref' => 'task-1', 'status' => 'done', 'url' => null, 'done_by' => 'person-2', 'done_at' => null]], $this->hub->workUpdates);

        $this->hub->down = true;
        $this->assertFalse($updates->tryReport('infodot:process-step:3f1e2d', new WorkReceipt('task-1', WorkReceipt::OPEN)));

        // Work that did not come from InfoDot is never reported.
        $this->hub->down = false;
        $updates->report('a task made here', new WorkReceipt('task-9', WorkReceipt::DONE));
        $this->assertCount(1, $this->hub->workUpdates);
    }

    public function test_a_receipt_read_back_refuses_an_unknown_status(): void
    {
        $this->assertNull(WorkReceipt::fromArray(['ref' => 'x', 'status' => 'finished']));
        $this->assertSame('done', WorkReceipt::fromArray(['ref' => 'x', 'status' => 'done'])?->status);
    }
}
