<?php

namespace Tests\Feature\Billing;

use App\Models\Billing\BillingPrice;
use App\Models\Billing\BillingProduct;
use App\Services\Billing\PriceBook;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CallsBillingApi;
use Tests\Concerns\SimulatesRaces;
use Tests\TestCase;

/** Central billing 2c: platforms define products, Finance prices them in approved, versioned prices. */
class BillingPriceBookTest extends TestCase
{
    use CallsBillingApi;
    use RefreshDatabase;
    use SimulatesRaces;

    private PriceBook $book;

    protected function setUp(): void
    {
        parent::setUp();
        $this->book = app(PriceBook::class);
        $this->billingPlatform('mines');
        $this->billingPlatform('infodot');
    }

    private function register(string $code = 'mines.allocation.adt', array $body = [], string $platform = 'mines', string $key = 'put-0001')
    {
        return $this->billingCall('PUT', "/api/billing/v1/products/{$code}", $body + ['name' => 'ADT allocation', 'kind' => 'allocation', 'unit' => 'machine'], $platform, ['Idempotency-Key' => $key]);
    }

    private function approvedProduct(string $code = 'mines.allocation.adt'): BillingProduct
    {
        $this->register($code)->assertStatus(201);
        $product = BillingProduct::query()->where('code', $code)->firstOrFail();
        $product->forceFill(['status' => BillingProduct::APPROVED])->save();

        return $product;
    }

    public function test_a_platform_registers_a_product_that_starts_pending_and_can_rename_it(): void
    {
        $this->register()->assertStatus(201)->assertJsonPath('product.status', 'pending')->assertJsonPath('product.kind', 'allocation');
        $this->register(body: ['name' => 'ADT machine allocation'], key: 'put-0002')->assertOk()->assertJsonPath('product.name', 'ADT machine allocation');

        $this->assertSame(1, BillingProduct::count());
    }

    public function test_a_platform_can_only_register_codes_under_its_own_name(): void
    {
        $this->register('infodot.seat')->assertStatus(422)->assertJsonPath('error.code', 'product_code_invalid');
        $this->register('mines')->assertStatus(422);
        $this->register('mines.allocation.adt', ['kind' => 'gift'], key: 'put-0003')->assertStatus(422)->assertJsonPath('error.code', 'product_kind_invalid');
        $this->register('mines.allocation.adt', ['name' => ''], key: 'put-0004')->assertStatus(422)->assertJsonPath('error.code', 'product_fields_invalid');
        $this->assertSame(0, BillingProduct::count());
    }

    public function test_an_approved_product_keeps_its_kind_and_a_retired_one_cannot_be_changed(): void
    {
        $product = $this->approvedProduct();

        $this->register(body: ['kind' => 'seat'], key: 'put-0005')->assertStatus(409)->assertJsonPath('error.code', 'product_kind_locked');
        $product->forceFill(['status' => BillingProduct::RETIRED])->save();
        $this->register(key: 'put-0006')->assertStatus(409)->assertJsonPath('error.code', 'product_retired');
    }

    public function test_a_platform_never_sets_a_price_through_the_product_call(): void
    {
        $this->register(body: ['amount_cents' => 1, 'price' => 1])->assertStatus(201);

        $this->assertSame(0, BillingPrice::count());
    }

    public function test_a_price_is_seen_only_once_approved_and_only_for_an_approved_product(): void
    {
        $this->register()->assertStatus(201);
        $product = BillingProduct::sole();
        $price = $this->book->propose($product, 'month', 150000, true, 'Owner');

        $this->billingCall('GET', '/api/billing/v1/prices')->assertOk()->assertJsonCount(0, 'prices');
        $this->expectExceptionObject(new DomainException('product_not_approved'));

        try {
            $this->book->approve($price, 'Owner');
        } finally {
            $product->forceFill(['status' => BillingProduct::APPROVED])->save();
            $this->book->approve($price, 'Owner');
            $this->billingCall('GET', '/api/billing/v1/prices?product=mines.allocation.adt')->assertOk()
                ->assertJsonPath('prices.0.amount_cents', 150000)->assertJsonPath('prices.0.version', 1)->assertJsonPath('prices.0.vat_inclusive', true)
                ->assertJsonPath('prices.0.interval', 'month')->assertJsonPath('prices.0.currency', 'ZAR');
        }
    }

    public function test_a_new_version_replaces_the_old_one_from_its_start_and_the_old_one_is_kept(): void
    {
        $product = $this->approvedProduct();
        $v1 = $this->book->approve($this->book->propose($product, 'month', 150000, true, 'Owner'), 'Owner');
        $start = CarbonImmutable::now()->addMonth()->startOfDay();
        $v2 = $this->book->approve($this->book->propose($product, 'month', 160000, true, 'Owner', $start), 'Owner');

        $this->assertSame($v1->id, $this->book->current($product, 'month')->id);
        $this->assertTrue($v1->fresh()->valid_to->equalTo($start));
        $this->assertSame($v2->id, $this->book->current($product, 'month', $start->addDay())->id);
        $this->assertSame($v1->id, $this->book->current($product, 'month', $start->subSecond())->id);
        $this->assertSame(150000, $v1->fresh()->amount_cents);

        // a third version may not start before the one already scheduled
        $this->expectExceptionObject(new DomainException('price_overlaps_scheduled_version'));
        $this->book->approve($this->book->propose($product, 'month', 155000, true, 'Owner'), 'Owner');
    }

    public function test_intervals_are_priced_separately_and_a_rejected_proposal_never_shows(): void
    {
        $product = $this->approvedProduct();
        $this->book->approve($this->book->propose($product, 'month', 150000, true, 'Owner'), 'Owner');
        $this->book->approve($this->book->propose($product, 'year', 1620000, true, 'Owner'), 'Owner');
        $this->book->reject($this->book->propose($product, 'month', 1, true, 'Someone'), 'Owner');

        $prices = collect($this->billingCall('GET', '/api/billing/v1/prices')->assertOk()->json('prices'))->keyBy('interval');
        $this->assertSame(150000, $prices['month']['amount_cents']);
        $this->assertSame(1620000, $prices['year']['amount_cents']);
        $this->assertCount(2, $prices);
    }

    public function test_another_platforms_product_reads_as_not_found(): void
    {
        $this->approvedProduct();

        $this->billingCall('GET', '/api/billing/v1/prices?product=mines.allocation.adt', platform: 'infodot')->assertStatus(404)->assertJsonPath('error.code', 'product_not_found');
        $this->billingCall('GET', '/api/billing/v1/prices', platform: 'infodot')->assertOk()->assertJsonCount(0, 'prices');
    }

    public function test_amounts_are_parsed_without_floating_point(): void
    {
        $this->assertSame(150000, PriceBook::cents('1500'));
        $this->assertSame(150000, PriceBook::cents('1 500.00'));
        $this->assertSame(1620050, PriceBook::cents('16200,5'));
        $this->assertSame(1, PriceBook::cents('0.01'));
        foreach (['', '-5', '1.234', 'R100', '1e3'] as $bad) {
            try {
                PriceBook::cents($bad);
                $this->fail("{$bad} was accepted");
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_commands_propose_approve_and_list_prices(): void
    {
        $this->register()->assertStatus(201);

        $this->artisan('billing:product', ['code' => 'mines.allocation.adt', '--approve' => true])->assertSuccessful();
        $this->artisan('billing:price', ['action' => 'propose', 'target' => 'mines.allocation.adt', '--interval' => 'month', '--amount' => '1500.00', '--by' => 'Owner'])->assertFailed(); // VAT not stated
        $this->artisan('billing:price', ['action' => 'propose', 'target' => 'mines.allocation.adt', '--interval' => 'month', '--amount' => '1500.00', '--vat-inclusive' => true, '--by' => 'Owner'])->assertSuccessful();
        $price = BillingPrice::sole();
        $this->assertSame('proposed', $price->status);

        $this->artisan('billing:price', ['action' => 'approve', 'target' => $price->id])->assertFailed(); // no approver named
        $this->artisan('billing:price', ['action' => 'approve', 'target' => $price->id, '--by' => 'Owner'])->assertSuccessful();
        $this->assertSame('Owner', $price->fresh()->approved_by);
        $this->artisan('billing:price', ['action' => 'list'])->assertSuccessful();
    }

    public function test_a_version_approved_at_the_same_moment_replaces_the_old_one(): void
    {
        $product = $this->approvedProduct();
        $this->freezeSecond();

        $first = $this->book->approve($this->book->propose($product, 'month', 150000, true, 'Owner'), 'Owner');
        $second = $this->book->approve($this->book->propose($product, 'month', 160000, true, 'Owner'), 'Owner');

        $this->assertTrue($first->fresh()->valid_to->equalTo($second->valid_from));
        $this->assertSame($second->id, $this->book->current($product, 'month')->id);
        $this->assertSame(160000, $this->book->current($product, 'month')->amount_cents);
    }

    public function test_a_product_registered_by_two_requests_at_once_is_one_product(): void
    {
        $this->raceAfterQuery('from "billing_products" where "code"', fn () => DB::table('billing_products')->insert([
            'billing_platform_id' => DB::table('billing_platforms')->where('code', 'mines')->value('id'), 'code' => 'mines.allocation.adt',
            'name' => 'ADT allocation', 'kind' => 'allocation', 'unit' => 'machine', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]));

        $this->register()->assertSuccessful()->assertJsonPath('product.code', 'mines.allocation.adt');

        $this->assertSame(1, BillingProduct::count());
    }

    public function test_two_proposals_at_once_take_the_next_versions(): void
    {
        $product = $this->approvedProduct();
        $this->raceAfterQuery('max("version")', fn () => DB::table('billing_prices')->insert([
            'billing_product_id' => $product->id, 'interval' => 'month', 'version' => 1, 'amount_cents' => 100, 'currency' => 'ZAR',
            'vat_inclusive' => true, 'status' => 'proposed', 'proposed_by' => 'Other', 'created_at' => now(), 'updated_at' => now(),
        ]));

        $price = DB::transaction(fn () => $this->book->propose($product, 'month', 150000, true, 'Owner'));

        $this->assertSame(2, $price->version);
        $this->assertSame(2, BillingPrice::count());
    }
}
