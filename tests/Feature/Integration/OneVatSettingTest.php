<?php

namespace Tests\Feature\Integration;

use App\Models\Sales\SalesProfile;
use App\Models\Tax\TaxProfile;
use App\Services\Sales\Support\VatStatus;
use App\Support\Ledger\LedgerContext;
use App\Support\Tax\VatNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTaxFixtures;
use Tests\TestCase;

/**
 * VAT registration is one setting. Before a Tax profile exists the Business profile holds it; once the Tax profile exists it is
 * set there only, the Business profile shows it without letting it be changed, and the stored copies are kept the same.
 */
class OneVatSettingTest extends TestCase
{
    use BuildsTaxFixtures;
    use RefreshDatabase;

    private const BUSINESS = ['legal_name' => 'Acme (Pty) Ltd', 'default_terms_days' => 30, 'quote_validity_days' => 30, 'reminder_before_days' => 3];

    private const TAX = ['jurisdiction' => 'ZA', 'legal_entity' => 'company', 'tax_regime' => 'standard', 'vat_category' => 'B', 'vat_basis' => 'invoice', 'financial_year_end_month' => 2, 'accounting_basis' => 'accrual'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->taxLedger();
    }

    private function owner(): static
    {
        return $this->inCompany($this->people['owner'], $this->acme);
    }

    private function business(): SalesProfile
    {
        return LedgerContext::run($this->tax, fn () => SalesProfile::query()->forContext($this->tax)->firstOrFail());
    }

    private function taxProfile(): ?TaxProfile
    {
        return LedgerContext::run($this->tax, fn () => TaxProfile::query()->forContext($this->tax)->first());
    }

    public function test_the_vat_number_has_one_rule(): void
    {
        $this->assertSame('4123456789', VatNumber::normalise(' 4123 456-789 '));
        $this->assertNull(VatNumber::normalise('   '));
        $this->assertTrue(VatNumber::isValid('4123456789'));
        foreach (['412345678', '41234567890', '5123456789', '41234A6789', 'ANYTHING'] as $bad) {
            $this->assertFalse(VatNumber::isValid($bad), $bad);
        }
    }

    public function test_the_business_profile_refuses_a_vat_number_that_is_not_one(): void
    {
        foreach (['anything at all', '123', '5123456789', '41234567890'] as $bad) {
            $this->owner()->put(route('sales.profile.update'), self::BUSINESS + ['vat_registered' => '1', 'vat_number' => $bad])
                ->assertSessionHasErrors(['vat_number' => VatNumber::ZA_MESSAGE]);
        }
        $this->owner()->put(route('sales.profile.update'), self::BUSINESS + ['vat_registered' => '1', 'vat_number' => '4123 456 789'])
            ->assertSessionHasNoErrors();

        $this->assertSame('4123456789', $this->business()->vat_number);
        $this->assertTrue($this->business()->vat_registered);
    }

    public function test_the_tax_profile_refuses_the_same_bad_numbers_and_stores_the_number_without_spaces(): void
    {
        foreach (['123456789', '5123456789', '412345678901'] as $bad) {
            $this->owner()->put(route('tax.profile.update'), self::TAX + ['vat_registered' => '1', 'vat_number' => $bad])
                ->assertSessionHasErrors(['vat_number' => VatNumber::ZA_MESSAGE]);
        }
        $this->owner()->put(route('tax.profile.update'), self::TAX + ['vat_registered' => '1', 'vat_number' => '4123 456 789'])
            ->assertSessionHasNoErrors();

        $this->assertSame('4123456789', $this->taxProfile()->vat_number);
    }

    public function test_a_new_tax_profile_starts_from_what_the_business_profile_already_says(): void
    {
        $this->owner()->put(route('sales.profile.update'), self::BUSINESS + ['vat_registered' => '1', 'vat_number' => '4123456789'])->assertSessionHasNoErrors();
        $this->assertNull($this->taxProfile());

        $page = $this->owner()->get(route('tax.profile.edit'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<input[^>]*name="vat_registered"[^>]*checked/', $page);
        $this->assertStringContainsString('value="4123456789"', $page);
        $this->assertStringContainsString('Started from your Business profile', $page);
    }

    public function test_saving_the_tax_profile_makes_the_business_profile_agree(): void
    {
        $this->owner()->put(route('sales.profile.update'), self::BUSINESS + ['vat_registered' => '1', 'vat_number' => '4123456789'])->assertSessionHasNoErrors();

        // The Tax profile says "not registered": that is the answer everywhere, including the Business profile's own copy.
        $this->owner()->put(route('tax.profile.update'), self::TAX)->assertSessionHasNoErrors();
        $this->assertFalse($this->business()->vat_registered);
        $this->assertFalse(LedgerContext::run($this->tax, fn () => app(VatStatus::class)->isRegistered($this->tax)));

        $this->owner()->put(route('tax.profile.update'), self::TAX + ['vat_registered' => '1', 'vat_number' => '4987654321'])->assertSessionHasNoErrors();
        $this->assertTrue($this->business()->vat_registered);
        $this->assertSame('4987654321', $this->business()->vat_number);
        $this->assertSame('4987654321', LedgerContext::run($this->tax, fn () => app(VatStatus::class)->vatNumber($this->tax)));
    }

    public function test_with_a_tax_profile_the_business_profile_shows_vat_and_cannot_change_it(): void
    {
        $this->owner()->put(route('sales.profile.update'), self::BUSINESS)->assertSessionHasNoErrors();
        $this->owner()->put(route('tax.profile.update'), self::TAX + ['vat_registered' => '1', 'vat_number' => '4123456789'])->assertSessionHasNoErrors();

        $page = $this->owner()->get(route('sales.profile.edit'))->assertOk()->getContent();
        $this->assertStringContainsString('Registered: VAT is charged on invoices', $page);
        $this->assertStringContainsString('4123456789', $page);
        $this->assertStringContainsString(route('tax.profile.edit'), $page);
        $this->assertStringNotContainsString('name="vat_registered"', $page);
        $this->assertStringNotContainsString('name="vat_number"', $page);

        // A stale or hand-made post cannot switch VAT off or change the number behind the Tax profile's back.
        $this->owner()->put(route('sales.profile.update'), self::BUSINESS + ['trading_name' => 'Acme', 'vat_number' => 'anything'])->assertSessionHasNoErrors();
        $business = $this->business();
        $this->assertTrue($business->vat_registered);
        $this->assertSame('4123456789', $business->vat_number);
        $this->assertSame('Acme', $business->trading_name);
        $this->assertTrue($this->taxProfile()->vat_registered);
    }
}
