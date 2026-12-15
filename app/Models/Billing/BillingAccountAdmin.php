<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;

/**
 * A person added by name to an account's billing: owner or billing_admin (see and pay) or viewer (see). The company's owner and InfoDot
 * admins have billing access without a row here (BillingAccess).
 *
 * @property int $id
 * @property int $billing_account_id
 * @property string $infodot_user_uuid
 * @property string $role
 * @property string $added_by
 */
class BillingAccountAdmin extends Model
{
    public const ROLES = ['owner', 'billing_admin', 'viewer'];

    protected $guarded = [];
}
