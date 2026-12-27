<?php

namespace App\Support\Ledger;

use App\Enums\Capability;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner, 2026-12-25: an ordinary member of a company never sees its books. Their own expense claims are all there is for them here, until an
 * owner or finance manager gives them a role.
 *
 * This is a list of what is OPEN to them, not of what is closed: a page added later is closed to them until someone adds it here on purpose.
 * ResolveLedgerContext asks it on every signed-in request about a ledger. The record rules (PurchasePolicy, AttachmentPolicy, and canRead()
 * everywhere else) say the same thing again underneath.
 */
final class OwnClaimsOnly
{
    public const OPEN = [
        'purchases.claims.index', 'purchases.claims.create', 'purchases.claims.store', 'purchases.claims.show', 'purchases.claims.edit',
        'purchases.claims.update', 'purchases.claims.destroy', 'purchases.claims.submit', 'purchases.claims.withdraw',
        'purchases.claims.lines.attachments.store',
        'attachments.show',      // a receipt on their own claim (AttachmentPolicy decides which)
        'infodot.work.open',     // the link from an InfoDot process step
        'ledger.context.switch', // to their own ledger or another company
        'privacy.export',        // everything held about them
    ];

    /** Also open while the business lets its members ask for things to be bought. Ordering, sending, closing and the PDF are not theirs. */
    public const OPEN_FOR_REQUESTS = [
        'purchases.orders.index', 'purchases.orders.create', 'purchases.orders.store', 'purchases.orders.show', 'purchases.orders.edit',
        'purchases.orders.update', 'purchases.orders.destroy', 'purchases.orders.submit', 'purchases.orders.withdraw', 'purchases.orders.cancel',
        'purchases.orders.receive', 'purchases.orders.receipts.undo',
    ];

    /** The answer for a page that is not theirs to open, or null to carry on. */
    public static function refusal(Request $request, User $user): ?Response
    {
        $access = LedgerAccess::current($user);
        if ($request->routeIs(...self::OPEN) || $access?->ownClaimsOnly() !== true) {
            return null;
        }

        $mayRequest = $access->can(Capability::RequestPurchase);
        if ($mayRequest && $request->routeIs(...self::OPEN_FOR_REQUESTS)) {
            return null;
        }

        // The command centre is where every sign-in and the logo lead: their claims stand in for it.
        if ($request->routeIs('dashboard')) {
            return redirect()->route('purchases.claims.index');
        }

        abort(403, 'Your role here covers your own expense claims'.($mayRequest ? ' and purchase requests' : '').' only. The company owner or a finance manager can give you a role in Dot.Finance.');
    }
}
