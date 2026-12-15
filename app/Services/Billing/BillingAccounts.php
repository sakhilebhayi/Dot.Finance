<?php

namespace App\Services\Billing;

use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingAccountAdmin;
use App\Models\Billing\BillingPlatform;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Finds or makes the billing account of an InfoDot company and links the calling platform to it (central billing 2d). A platform fills
 * the name, email and VAT number only where they are empty: it never overwrites what another platform or Finance set.
 */
final class BillingAccounts
{
    /** @param  array{company_uuid?: mixed, name?: mixed, billing_email?: mixed, vat_number?: mixed}  $input */
    public function findOrCreate(BillingPlatform $platform, array $input): BillingAccount
    {
        $company = strtolower(trim((string) ($input['company_uuid'] ?? '')));
        $name = trim((string) ($input['name'] ?? ''));
        $email = isset($input['billing_email']) && $input['billing_email'] !== '' ? strtolower(trim((string) $input['billing_email'])) : null;
        $vat = isset($input['vat_number']) && $input['vat_number'] !== '' ? preg_replace('/\s+/', '', (string) $input['vat_number']) : null;

        if (! Str::isUuid($company)) {
            throw new DomainException('company_uuid_invalid');
        }
        if ($name === '' || mb_strlen($name) > 120) {
            throw new DomainException('name_invalid');
        }
        if ($email !== null && (mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            throw new DomainException('billing_email_invalid');
        }
        // A South African VAT number is ten digits starting with 4.
        if ($vat !== null && preg_match('/^4\d{9}$/', (string) $vat) !== 1) {
            throw new DomainException('vat_number_invalid');
        }

        $account = BillingAccount::query()->where('infodot_company_uuid', $company)->first();

        if ($account === null) {
            try {
                // Its own savepoint: on Postgres a duplicate key from a parallel request would otherwise abort the caller's transaction.
                $account = DB::transaction(fn () => BillingAccount::query()->create(['uuid' => (string) Str::uuid(), 'infodot_company_uuid' => $company, 'name' => $name, 'billing_email' => $email, 'vat_number' => $vat, 'status' => 'active']));
            } catch (UniqueConstraintViolationException) {
                $account = BillingAccount::query()->where('infodot_company_uuid', $company)->firstOrFail();
            }
        }

        if (! $account->wasRecentlyCreated) {
            $account->fill(array_filter([
                'billing_email' => $account->billing_email === null ? $email : null,
                'vat_number' => $account->vat_number === null ? $vat : null,
            ], fn ($v) => $v !== null))->save();
        }

        try {
            DB::transaction(fn () => $account->platforms()->syncWithoutDetaching([$platform->id]));
        } catch (UniqueConstraintViolationException) {
            // a parallel request linked the same platform first
        }

        return $account;
    }

    public function addAdmin(BillingAccount $account, string $userUuid, string $role, string $addedBy): BillingAccountAdmin
    {
        if (! in_array($role, BillingAccountAdmin::ROLES, true) || trim($userUuid) === '' || trim($addedBy) === '') {
            throw new DomainException('admin_invalid');
        }

        return BillingAccountAdmin::query()->updateOrCreate(
            ['billing_account_id' => $account->id, 'infodot_user_uuid' => trim($userUuid)],
            ['role' => $role, 'added_by' => mb_substr(trim($addedBy), 0, 120)],
        );
    }

    public function removeAdmin(BillingAccount $account, string $userUuid): void
    {
        BillingAccountAdmin::query()->where('billing_account_id', $account->id)->where('infodot_user_uuid', trim($userUuid))->delete();
    }
}
