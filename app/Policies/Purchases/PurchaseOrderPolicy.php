<?php

namespace App\Policies\Purchases;

use App\Enums\Capability;
use App\Models\Purchases\PurchaseOrder;
use App\Models\User;
use App\Support\Ledger\LedgerAccess;

/**
 * Who may do what with a purchase request or order, always asked against the record's own ledger.
 *
 *   read                                 anyone who may read the books; an ordinary member the business lets ask (PurchaseSetting), their own
 *   ask for something, change a draft    request-purchase, their own; or enter-bill, anyone's
 *   take back a waiting request          the person who sent it, or whoever manages approvals (the approvals engine says the same)
 *   order, send, close                   enter-bill
 *   say what arrived                     enter-bill, or the person who asked for it
 *   cancel                               enter-bill; before it is ordered also the person who asked
 *
 * Approving is not here: the approvals engine decides that, and never lets the person who asked approve.
 */
class PurchaseOrderPolicy
{
    public function viewAny(User $user): bool
    {
        $access = LedgerAccess::current($user);

        return $access !== null && ($access->canRead() || $access->can(Capability::RequestPurchase));
    }

    public function view(User $user, PurchaseOrder $order): bool
    {
        return $this->can($user, $order, Capability::ViewFinance) || $this->isOwn($user, $order);
    }

    public function create(User $user): bool
    {
        return LedgerAccess::current($user)?->can(Capability::RequestPurchase) ?? false;
    }

    public function update(User $user, PurchaseOrder $order): bool
    {
        return $order->status === 'draft' && $this->submit($user, $order);
    }

    public function delete(User $user, PurchaseOrder $order): bool
    {
        return $this->update($user, $order);
    }

    public function submit(User $user, PurchaseOrder $order): bool
    {
        return $this->isOwn($user, $order) || $this->can($user, $order, Capability::EnterBill);
    }

    public function withdraw(User $user, PurchaseOrder $order): bool
    {
        return ($order->submitted_by === $user->id && $this->can($user, $order, Capability::RequestPurchase)) || $this->can($user, $order, Capability::ManageApprovals);
    }

    public function place(User $user, PurchaseOrder $order): bool
    {
        return $this->can($user, $order, Capability::EnterBill);
    }

    /** The person who asked is usually the one the goods come to. Whoever approves the bill still sees what they recorded. */
    public function receive(User $user, PurchaseOrder $order): bool
    {
        return $this->submit($user, $order);
    }

    public function cancel(User $user, PurchaseOrder $order): bool
    {
        return $this->can($user, $order, Capability::EnterBill) || (! $order->wasOrdered() && $this->isOwn($user, $order));
    }

    private function isOwn(User $user, PurchaseOrder $order): bool
    {
        return $order->created_by === $user->id && $this->can($user, $order, Capability::RequestPurchase);
    }

    private function can(User $user, PurchaseOrder $order, Capability $capability): bool
    {
        return LedgerAccess::forRow($user, $order)?->can($capability) ?? false;
    }
}
