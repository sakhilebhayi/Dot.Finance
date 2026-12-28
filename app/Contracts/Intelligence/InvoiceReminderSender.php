<?php

namespace App\Contracts\Intelligence;

use App\Models\Shared\Party;
use App\Models\User;
use App\Support\Ledger\LedgerContext;

/**
 * Sends a payment reminder to a customer. Owned by the Sales module: customer-facing mail is its job, not the
 * assistant's. The default says it is not available, and the assistant then offers no reminder draft.
 */
interface InvoiceReminderSender
{
    public function available(): bool;

    /** Why this ledger can send no reminder right now, in words for the person asking; null when it can. */
    public function blockedBecause(LedgerContext $context): ?string;

    /** Send (or queue) the reminder for the customer's overdue invoices. Return a short result sentence. */
    public function send(Party $customer, User $by): string;
}
