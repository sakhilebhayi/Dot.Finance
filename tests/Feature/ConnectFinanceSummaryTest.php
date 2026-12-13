<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Money;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsPurchases;
use Tests\TestCase;

/**
 * GET /api/connect/v1/summary: a business's money position in totals, for those Finance lets view its finances, and never a
 * customer, supplier or document.
 */
class ConnectFinanceSummaryTest extends TestCase
{
    use BuildsPurchases;
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OWNER = '22222222-2222-4222-8222-222222222222';

    private const VIEWER = '33333333-3333-4333-8333-333333333333';

    private const STRANGER = '55555555-5555-4555-8555-555555555555';

    private FakeHub $hub;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->setUpPurchases();

        config(['ecosystem.infodot.entitlement_check' => false, 'dotconnect.enabled' => true, 'dotconnect.platform' => 'finance', 'dotconnect.hub' => FakeHub::URL, 'dotconnect.secret' => Str::random(40)]);
        $this->hub = (new FakeHub)->install();

        $this->company->forceFill(['infodot_team_uuid' => self::COMPANY])->save();
        $this->owner->forceFill(['infodot_user_uuid' => self::OWNER])->save();
        $this->member('viewer')->forceFill(['infodot_user_uuid' => self::VIEWER])->save();
        User::factory()->create(['infodot_user_uuid' => self::STRANGER]);

        $this->postedBill();                                           // R1,150.00, due 2026-12-02 (30 days' terms)
        $this->postedBill(['bill_date' => '2026-12-10']);              // R1,150.00, due 2027-01-09
        $this->draftBill();                                            // a draft owes nothing
        Carbon::setTestNow('2026-12-20 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ask(string $person, string $use = 'on_behalf')
    {
        $claims = ['aud' => 'finance', 'azp' => 'brain', 'sub' => $use === 'service' ? 'platform:brain' : $person, 'use' => $use, 'role' => 'owner', 'scope' => 'summary.read']
            + ($use === 'service' ? [] : ['company' => self::COMPANY]);

        return $this->withToken($this->hub->pass($claims))->getJson('/api/connect/v1/summary'.($use === 'service' ? '?company='.self::COMPANY : ''));
    }

    public function test_the_owner_gets_the_money_position_and_never_a_supplier_or_document(): void
    {
        $response = $this->ask(self::OWNER)->assertOk()->assertJsonPath('company_uuid', self::COMPANY);
        $summary = $response->json('summary');

        $this->assertSame('ZAR', $summary['currency']);
        $this->assertSame(Money::format(230_000, 'ZAR'), $summary['owed_to_suppliers']);
        $this->assertSame(Money::format(115_000, 'ZAR'), $summary['owed_to_suppliers_overdue']);
        $this->assertSame(1, $summary['supplier_bills_and_claims_overdue']);
        $this->assertSame(Money::format(0, 'ZAR'), $summary['owed_by_customers']);
        $this->assertSame(0, $summary['bills_waiting_for_approval']);
        $this->assertNotNull($summary['cash_available']);
        $this->assertStringNotContainsString('Acme', $response->getContent());
        $this->assertStringNotContainsString('Cheque', $response->getContent());
    }

    public function test_a_viewer_sees_the_same_totals(): void
    {
        $this->assertSame(Money::format(230_000, 'ZAR'), $this->ask(self::VIEWER)->assertOk()->json('summary.owed_to_suppliers'));
    }

    public function test_an_outsider_and_a_platform_acting_as_itself_get_nothing(): void
    {
        $this->ask(self::STRANGER)->assertNotFound();
        $this->ask(self::OWNER, 'service')->assertNotFound();
    }
}
