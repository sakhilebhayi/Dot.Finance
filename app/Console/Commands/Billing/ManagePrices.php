<?php

namespace App\Console\Commands\Billing;

use App\Models\Billing\BillingPrice;
use App\Models\Billing\BillingProduct;
use App\Services\Billing\PriceBook;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * The price book from the command line (admin screens follow in 2g):
 *   billing:price list [product]
 *   billing:price propose <product> --interval=month --amount=1500.00 --vat-inclusive|--vat-exclusive --by="Name" [--from=2027-01-01] [--note=]
 *   billing:price approve <price id> --by="Name"
 *   billing:price reject <price id> --by="Name"
 * A proposal changes nothing that platforms see until it is approved.
 */
#[Signature('billing:price {action : list, propose, approve or reject} {target? : Product code, or price id} {--interval=} {--amount= : Rand, e.g. 1500.00} {--vat-inclusive} {--vat-exclusive} {--from= : Start date, default on approval} {--by= : Who is proposing or approving} {--note=}')]
#[Description('List, propose, approve or reject billing price versions')]
class ManagePrices extends Command
{
    public function handle(PriceBook $book): int
    {
        try {
            return match ((string) $this->argument('action')) {
                'list' => $this->list(),
                'propose' => $this->propose($book),
                'approve' => $this->decide($book, true),
                'reject' => $this->decide($book, false),
                default => $this->fail('The action is list, propose, approve or reject.'),
            };
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function list(): int
    {
        $query = BillingPrice::query()->with('product')->orderBy('billing_product_id')->orderBy('interval')->orderBy('version');
        if ($this->argument('target')) {
            $query->whereHas('product', fn ($q) => $q->where('code', (string) $this->argument('target')));
        }

        $this->table(['id', 'product', 'interval', 'v', 'amount', 'VAT', 'from', 'to', 'status', 'proposed by', 'approved by'], $query->get()->map(fn (BillingPrice $p) => [
            $p->id, $p->product->code, $p->interval, $p->version, 'R '.number_format($p->amount_cents / 100, 2, '.', ' '), $p->vat_inclusive ? 'incl' : 'excl',
            $p->valid_from?->toDateString() ?? '-', $p->valid_to?->toDateString() ?? '-', $p->status, $p->proposed_by, $p->approved_by ?? '-',
        ])->all());

        return self::SUCCESS;
    }

    private function propose(PriceBook $book): int
    {
        $product = BillingProduct::query()->where('code', (string) $this->argument('target'))->first();

        if ($product === null) {
            $this->error('No such product.');

            return self::FAILURE;
        }

        if ($this->option('vat-inclusive') === $this->option('vat-exclusive')) {
            $this->error('Say whether the amount includes VAT: --vat-inclusive or --vat-exclusive.');

            return self::FAILURE;
        }

        try {
            $from = $this->option('from') ? CarbonImmutable::parse((string) $this->option('from')) : null;
        } catch (Throwable) {
            $this->error('--from is not a date.');

            return self::FAILURE;
        }

        $price = $book->propose($product, (string) $this->option('interval'), PriceBook::cents((string) $this->option('amount')), (bool) $this->option('vat-inclusive'), (string) $this->option('by'), $from, $this->option('note'));
        $this->info("Proposed price {$price->id}: {$product->code} {$price->interval} version {$price->version}. Platforms see it only once approved.");

        return self::SUCCESS;
    }

    private function decide(PriceBook $book, bool $approve): int
    {
        $price = BillingPrice::query()->find((int) $this->argument('target'));

        if ($price === null) {
            $this->error('No such price.');

            return self::FAILURE;
        }

        $price = $approve ? $book->approve($price, (string) $this->option('by')) : $book->reject($price, (string) $this->option('by'));
        $this->info("Price {$price->id} {$price->status}".($approve ? ' from '.$price->valid_from?->toDateTimeString() : '').'.');

        return self::SUCCESS;
    }
}
