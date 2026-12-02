<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\Shared\Party;
use App\Services\Sales\Reminders;
use App\Support\Ledger\LedgerContext;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * EA-5 (E-08): the customer's own way to stop payment reminders, from the link in the email (a signed link, no sign-in). GET only asks
 * "stop reminders?" and changes nothing, so a mail scanner opening the link cannot opt anyone out; the POST (the button, or a mail client's
 * one-click) does it. It only ever switches reminders off, for that one customer, in the ledger that customer belongs to.
 */
class ReminderUnsubscribeController extends Controller
{
    public function show(Request $request, string $party): View
    {
        $this->party($request, ctype_digit($party) && strlen($party) < 18 ? (int) $party : 0);

        return view('sales.reminder-unsubscribe', ['done' => false, 'url' => $request->fullUrl()]);
    }

    public function stop(Request $request, string $party, Reminders $reminders): View
    {
        $reminders->setOptOut($this->party($request, ctype_digit($party) && strlen($party) < 18 ? (int) $party : 0), true);

        return view('sales.reminder-unsubscribe', ['done' => true, 'url' => $request->fullUrl()]);
    }

    /**
     * The person following this link has no session: the signature is the proof. A missing or bad signature, or a party that does not
     * exist, is a plain 404 (never a 403 that tells a guesser a customer id is real). The party is found in its own ledger.
     */
    private function party(Request $request, int $id): Party
    {
        abort_unless($request->hasValidSignature(), 404);

        // The ledger the customer belongs to is part of the signed link (u = person, t = company), so it cannot be changed without
        // breaking the signature, and the customer is looked up inside that ledger only.
        $user = $request->query('u');
        $team = $request->query('t');

        return Party::query()->forContext(LedgerContext::fromOwner(is_numeric($user) ? (int) $user : null, is_numeric($team) ? (int) $team : null))->findOrFail($id);
    }
}
