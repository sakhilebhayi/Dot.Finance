<?php

namespace App\Services\Billing;

use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingAccountAdmin;
use App\Models\Team;
use App\Models\User;

/**
 * Who may see or pay a business's bills in Finance (central billing 2d). In order: the owner of the company in Finance (owner); a person
 * added to the account by name (their role); an InfoDot owner or admin of the company, which Finance holds as the local admin role
 * (billing_admin). Editors and viewers of the company see nothing unless added by name. Membership itself follows InfoDot (EA-3).
 */
final class BillingAccess
{
    public function roleFor(User $user, BillingAccount $account): ?string
    {
        $team = Team::query()->where('infodot_team_uuid', $account->infodot_company_uuid)->where('personal_team', false)->first();

        if ($team !== null && $team->user_id === $user->id) {
            return 'owner';
        }

        if (filled($user->infodot_user_uuid)) {
            $added = BillingAccountAdmin::query()->where('billing_account_id', $account->id)->where('infodot_user_uuid', $user->infodot_user_uuid)->value('role');

            if (is_string($added)) {
                return $added;
            }
        }

        if ($team !== null && $team->users()->whereKey($user->id)->wherePivot('role', 'admin')->exists()) {
            return 'billing_admin';
        }

        return null;
    }

    public function canView(User $user, BillingAccount $account): bool
    {
        return $this->roleFor($user, $account) !== null;
    }

    public function canPay(User $user, BillingAccount $account): bool
    {
        return in_array($this->roleFor($user, $account), ['owner', 'billing_admin'], true);
    }
}
