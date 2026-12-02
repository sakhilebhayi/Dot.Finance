<?php

namespace Tests\Feature\Ea3;

use App\Exceptions\Controls\ControlsViolation;
use App\Services\Controls\ApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsPurchases;
use Tests\TestCase;

/** EA-3 (S-03): the approver is neither the person who submitted a record nor the person who prepared it. */
class PreparerCannotApproveTest extends TestCase
{
    use BuildsPurchases;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchases();
    }

    private function refused(callable $do): string
    {
        try {
            $do();
            $this->fail('expected a separation-of-duties refusal');
        } catch (ControlsViolation $e) {
            return $e->reason;
        }
    }

    public function test_the_person_who_prepared_a_bill_cannot_approve_it_after_someone_else_submitted_it(): void
    {
        $this->policy('bill', 100_000);
        $manager = $this->member('manager');           // finance manager: holds the approval capability
        $bookkeeper = $this->member('bookkeeper');
        $bill = $this->draftBill([], $manager);        // the manager prepares it
        $bill = $this->workflow()->submit($bookkeeper, $bill); // a bookkeeper submits it

        $request = app(ApprovalService::class)->latestFor($bill);
        $this->assertSame($bookkeeper->id, $request->requested_by);

        $this->assertSame('separation_of_duties', $this->refused(fn () => app(ApprovalService::class)->approve($manager, $request)));
        $this->assertSame('awaiting_approval', $bill->fresh()->status);
        $this->assertNotNull(app(ApprovalService::class)->eligibility($manager, $request));
    }

    public function test_a_third_person_can_approve_it(): void
    {
        $this->policy('bill', 100_000);
        $manager = $this->member('manager');
        $bookkeeper = $this->member('bookkeeper');
        $approver = $this->member('approver');
        $bill = $this->workflow()->submit($bookkeeper, $this->draftBill([], $manager));

        $request = app(ApprovalService::class)->latestFor($bill);

        $this->assertNull(app(ApprovalService::class)->eligibility($approver, $request));
        app(ApprovalService::class)->approve($approver, $request);
        $this->assertSame('open', $bill->fresh()->status);
    }

    public function test_the_person_who_submitted_still_cannot_approve(): void
    {
        $this->policy('bill', 100_000);
        $manager = $this->member('manager');
        $bill = $this->workflow()->submit($manager, $this->draftBill([], $manager));

        $this->assertSame('separation_of_duties', $this->refused(fn () => app(ApprovalService::class)->approve($manager, app(ApprovalService::class)->latestFor($bill))));
    }

    public function test_a_waiting_list_leaves_out_what_the_person_prepared(): void
    {
        $this->policy('bill', 100_000);
        $manager = $this->member('manager');
        $bookkeeper = $this->member('bookkeeper');
        $approver = $this->member('approver');
        $this->workflow()->submit($bookkeeper, $this->draftBill([], $manager));

        $this->assertCount(0, app(ApprovalService::class)->waitingFor($manager, $this->ctx));
        $this->assertCount(1, app(ApprovalService::class)->waitingFor($approver, $this->ctx));
    }
}
