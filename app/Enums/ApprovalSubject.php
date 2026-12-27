<?php

namespace App\Enums;

use App\Models\Purchases\PurchaseOrder;

/** The kinds of thing an approval policy can cover, and the capability that normally approves each. */
enum ApprovalSubject: string
{
    case Expense = 'expense';
    case Bill = 'bill';
    case Payment = 'payment';
    case Journal = 'journal';
    case Invoice = 'invoice';
    case PeriodClose = 'period_close';
    case Budget = 'budget';
    case Purchase = 'purchase';

    public function label(): string
    {
        return match ($this) {
            self::Expense => 'Expense claim',
            self::Bill => 'Supplier bill',
            self::Payment => 'Payment',
            self::Journal => 'Manual journal',
            self::Invoice => 'Invoice',
            self::PeriodClose => 'Period close',
            self::Budget => 'Budget',
            self::Purchase => 'Purchase request',
        };
    }

    /**
     * Whether the product actually stops the action until it is approved. A manual journal and a period close are posted and closed directly by
     * the person with the capability; a policy for them would be a promise nothing keeps (EA-9, S-2), so none can be created. Their own gate is
     * the capability itself (PostJournal, ClosePeriod), held only by the roles that should have it.
     * A purchase request is only a kind while purchase orders are switched on.
     */
    public function enforced(): bool
    {
        return $this === self::Purchase ? PurchaseOrder::enabled() : ! in_array($this, [self::Journal, self::PeriodClose], true);
    }

    /** @return list<self> the kinds a policy can be written for */
    public static function enforcedCases(): array
    {
        return array_values(array_filter(self::cases(), fn (self $s) => $s->enforced()));
    }

    public function plural(): string
    {
        return match ($this) {
            self::Expense => 'expense claims',
            self::Bill => 'bills',
            self::Payment => 'payments',
            self::Journal => 'manual journals',
            self::Invoice => 'invoices',
            self::PeriodClose => 'period closes',
            self::Budget => 'budgets',
            self::Purchase => 'purchase requests',
        };
    }

    /** The capability a person needs to approve this kind of subject (a policy may name another). */
    public function defaultCapability(): Capability
    {
        return match ($this) {
            self::Expense => Capability::ApproveExpense,
            self::Bill => Capability::ApproveBill,
            self::Payment => Capability::ApprovePayment,
            self::Journal => Capability::PostJournal,
            self::Invoice => Capability::ApproveInvoice,
            self::PeriodClose => Capability::ClosePeriod,
            self::Budget => Capability::ApproveBudget,
            self::Purchase => Capability::ApprovePurchase,
        };
    }

    /** Capabilities a policy may require of its approvers. @return list<Capability> */
    public static function approverCapabilities(): array
    {
        return [
            Capability::ApproveExpense, Capability::ApproveBill, Capability::ApprovePayment, Capability::ApproveInvoice,
            Capability::ApproveBudget, Capability::PostJournal, Capability::ClosePeriod, Capability::ApprovePurchase,
        ];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }
}
