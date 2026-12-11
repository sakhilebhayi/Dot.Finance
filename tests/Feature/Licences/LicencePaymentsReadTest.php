<?php

namespace Tests\Feature\Licences;

use App\Models\Licences\LicenceBatch;
use App\Models\Licences\LicencePayment;
use App\Services\Licences\LicenceSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsLicences;
use Tests\TestCase;

/**
 * Commercial readiness C4: InfoDot reads a company's licence payments and their invoices for its billing page. Signed over the path,
 * company-specific, read-only, and nothing about the card or the payer leaves Finance.
 */
class LicencePaymentsReadTest extends TestCase
{
    use BuildsLicences;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLicences();
        $this->configureWebhook();
        $this->configurePush();
        Http::fake(['infodot.test/*' => Http::response(['status' => 'applied'], 200)]);
    }

    private function paid(): LicenceBatch
    {
        [$batch, $ref] = $this->checkedOut();
        $this->paystack->pay($ref, ['plan_code' => 'PLN_fake1'], 29700);
        $this->webhook($this->chargeSuccess($ref))->assertOk();

        return $batch->fresh();
    }

    private function read(string $team, ?string $secret = null, ?int $ts = null, ?string $path = null): TestResponse
    {
        $ts ??= time();
        $path ??= '/api/licences/payments/'.$team;

        return $this->call('GET', '/api/licences/payments/'.$team, [], [], [], $this->transformHeadersToServerVars([
            'X-InfoDot-Timestamp' => (string) $ts, 'X-InfoDot-Signature' => LicenceSignature::signRead($secret ?? $this->licenceSecret, $ts, 'GET', $path),
        ]));
    }

    public function test_a_company_reads_its_own_payments_with_the_invoice(): void
    {
        $batch = $this->paid();
        $payment = LicencePayment::query()->where('licence_batch_id', $batch->id)->firstOrFail();

        $response = $this->read($batch->team_uuid)->assertOk()
            ->assertJsonPath('team_uuid', $batch->team_uuid)
            ->assertJsonCount(1, 'payments')
            ->assertJsonPath('payments.0.amount_minor', 29700)
            ->assertJsonPath('payments.0.currency', $payment->currency)
            ->assertJsonPath('payments.0.kind', 'initial')
            ->assertJsonPath('payments.0.batch_uuid', $batch->batch_uuid)
            ->assertJsonPath('payments.0.quantity', $batch->quantity);

        $row = $response->json('payments.0');
        $this->assertArrayHasKey('invoice', $row);
        $this->assertArrayNotHasKey('paystack_reference', $row, 'The card reference stays in Finance.');
        $this->assertStringNotContainsString($payment->paystack_reference, $response->getContent());
    }

    public function test_another_company_gets_an_empty_list_and_bad_signatures_are_refused(): void
    {
        $batch = $this->paid();

        $this->read('99999999-9999-4999-8999-999999999999')->assertOk()->assertJsonPath('payments', []);
        $this->read($batch->team_uuid, 'wrong')->assertStatus(401);
        $this->read($batch->team_uuid, null, time() - 400)->assertStatus(401);
        // A signature for another company's path is not accepted for this one.
        $this->read($batch->team_uuid, null, null, '/api/licences/payments/99999999-9999-4999-8999-999999999999')->assertStatus(401);
        $this->call('GET', '/api/licences/payments/'.$batch->team_uuid, [], [], [], ['HTTP_ACCEPT' => 'application/json'])->assertStatus(401);
    }

    public function test_money_no_batch_could_be_tied_to_is_never_shown(): void
    {
        $batch = $this->paid();
        LicencePayment::query()->where('licence_batch_id', $batch->id)->update(['status' => 'unmatched']);

        $this->read($batch->team_uuid)->assertOk()->assertJsonPath('payments', []);
    }
}
