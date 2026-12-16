<?php

namespace App\Console\Commands\Billing;

use App\Models\Billing\BillingProduct;
use App\Services\Billing\PriceBook;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Lists the products platforms have registered, and approves or retires one. Approving makes it priceable; retiring stops new sales. */
#[Signature('billing:product {code? : Product code} {--approve} {--retire}')]
#[Description('List billing products, or approve or retire one')]
class ManageProducts extends Command
{
    public function handle(PriceBook $book): int
    {
        $code = $this->argument('code');

        if ($code === null) {
            $this->table(['code', 'platform', 'name', 'kind', 'unit', 'status'], BillingProduct::query()->with('platform')->orderBy('code')->get()
                ->map(fn (BillingProduct $p) => [$p->code, $p->platform->code, $p->name, $p->kind, $p->unit, $p->status])->all());

            return self::SUCCESS;
        }

        $product = BillingProduct::query()->where('code', (string) $code)->first();

        if ($product === null) {
            $this->error('No such product.');

            return self::FAILURE;
        }

        if ($this->option('approve') === $this->option('retire')) {
            $this->error('Give --approve or --retire.');

            return self::FAILURE;
        }

        try {
            $product = $this->option('approve') ? $book->approveProduct($product, 'console') : $book->retireProduct($product, 'console');
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("{$product->code}: {$product->status}");

        return self::SUCCESS;
    }
}
