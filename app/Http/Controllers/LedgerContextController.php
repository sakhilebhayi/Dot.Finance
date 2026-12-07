<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Ledger\LedgerContext;
use App\Support\Ledger\LedgerContextManager;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Support\Connect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Switches the active ledger (personal or one of the person's companies). The choice is
 * validated against what the person belongs to; anything else is a 404 and changes nothing.
 * It lands on the dashboard because ids on the page being left belong to the old ledger.
 */
class LedgerContextController extends Controller
{
    public function update(Request $request, LedgerContextManager $contexts): RedirectResponse
    {
        $requested = $request->input('context');

        $context = $contexts->resolve($request->user(), is_string($requested) || is_int($requested) ? $requested : false);

        abort_if($context === null, 404);

        $contexts->remember($context);
        $this->tellInfoDot($request->user(), $context);

        return redirect()->route('dashboard')->with('status', 'Now working in '.($context->isCompany() ? $context->label().' (company ledger).' : 'your personal ledger.'));
    }

    /**
     * R-81 phase 3: a company chosen here becomes the person's active business in InfoDot, so the other platforms open
     * in it too. Said after the response has gone, and never in the way: the switch here stands whether or not
     * InfoDot takes it. Nothing is said for the personal ledger, an unlinked company, or with Dot Connect off.
     */
    private function tellInfoDot(User $user, LedgerContext $context): void
    {
        $person = (string) $user->infodot_user_uuid;
        $company = $context->isCompany() ? (string) $context->team()?->infodot_team_uuid : '';

        if (! Connect::enabled() || $person === '' || $company === '') {
            return;
        }

        defer(function () use ($person, $company): void {
            if (! app(PersonContext::class)->choose($person, $company)) {
                Log::notice('Dot Connect: InfoDot did not record the business chosen here.', ['platform' => Connect::platform()]);
            }
        });
    }
}
