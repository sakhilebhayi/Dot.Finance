<?php

namespace App\Http\Controllers\Controls;

use App\Enums\Capability;
use App\Enums\FinanceRole;
use App\Models\Purchases\PurchaseSetting;
use App\Models\User;
use App\Services\Controls\LedgerRoles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Members and roles of the active ledger. Roles are refined here; InfoDot stays the ceiling. */
class MembersController extends ControlsBaseController
{
    public function index(LedgerRoles $roles): View
    {
        $access = $this->authorizeAny(Capability::ManageMembers, Capability::ViewAudit);

        return view('controls.members', [
            'members' => $roles->members($this->ledger()),
            'access' => $access,
            'roles' => FinanceRole::cases(),
            'membersMayRequest' => PurchaseSetting::membersMayRequest($this->ledger()),
        ]);
    }

    public function update(Request $request, int $member, LedgerRoles $roles): RedirectResponse
    {
        $this->authorizeAny(Capability::ManageMembers);

        $data = $request->validate([
            'role' => ['required', 'string', Rule::in([...FinanceRole::values(), 'inherit'])],
        ]);

        $context = $this->ledger();
        $user = $roles->members($context)->pluck('user')->firstWhere('id', $member) ?? abort(404);
        $role = $data['role'] === 'inherit' ? null : FinanceRole::from($data['role']);

        return $this->attempt(fn () => $roles->assign($request->user(), $context, $user instanceof User ? $user : abort(404), $role), 'Role updated.');
    }

    /** Whether ordinary members may ask for something to be bought. */
    public function purchaseRequests(Request $request): RedirectResponse
    {
        $this->authorizeAny(Capability::ManageMembers);
        $context = $this->ledger();
        abort_unless($context->isCompany(), 403);

        $allow = $request->boolean('members_may_request');
        PurchaseSetting::forLedger($context)->fill($context->ownerAttributes() + ['members_may_request' => $allow])->save();

        return back()->with('status', $allow ? 'Ordinary members can now ask for something to be bought.' : 'Ordinary members can no longer ask for something to be bought. What they already asked for stays on record.');
    }
}
