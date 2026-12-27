<?php

namespace App\Policies\Purchases;

use App\Enums\Capability;
use App\Models\Purchases\StockItem;
use App\Models\User;
use App\Support\Ledger\LedgerAccess;

/** Anyone who may read the books sees the stock; whoever enters bills keeps it. Always asked against the record's own ledger. */
class StockItemPolicy
{
    public function viewAny(User $user): bool
    {
        return LedgerAccess::current($user)?->can(Capability::ViewFinance) ?? false;
    }

    public function view(User $user, StockItem $item): bool
    {
        return LedgerAccess::forRow($user, $item)?->can(Capability::ViewFinance) ?? false;
    }

    public function create(User $user): bool
    {
        return LedgerAccess::current($user)?->can(Capability::EnterBill) ?? false;
    }

    public function update(User $user, StockItem $item): bool
    {
        return LedgerAccess::forRow($user, $item)?->can(Capability::EnterBill) ?? false;
    }
}
