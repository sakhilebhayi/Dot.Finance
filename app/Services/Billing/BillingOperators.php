<?php

namespace App\Services\Billing;

use App\Enums\Capability;
use App\Enums\FinanceRole;
use App\Models\User;
use App\Support\Ledger\LedgerAccess;

/**
 * Who may run ecosystem billing in Finance (central billing 2g). Billing is an operator right, not a ledger right: every business
 * owns its own ledger in Finance, so "owner" alone means nothing here. Only people working in the seller's own company ledger
 * (licences.seller.team_uuid) count, and only as owner or finance manager there. With no seller configured, nobody does.
 *
 *  billing.admin   see the billing desk, approve products and prices
 *  billing.refund  billing.admin and allowed to approve payments in the seller's ledger: approve or reject refunds
 */
final class BillingOperators
{
    public static function isAdmin(User $user): bool
    {
        $seller = trim((string) config('licences.seller.team_uuid'));
        $access = LedgerAccess::current($user);

        if ($seller === '' || $access === null || ! $access->context()->isCompany()) {
            return false;
        }

        $team = $access->context()->team();

        return $team !== null && hash_equals(strtolower($seller), strtolower((string) $team->infodot_team_uuid))
            && in_array($access->financeRole(), [FinanceRole::Owner, FinanceRole::FinanceManager], true);
    }

    public static function mayRefund(User $user): bool
    {
        return self::isAdmin($user) && (LedgerAccess::current($user)?->can(Capability::ApprovePayment) ?? false);
    }
}
