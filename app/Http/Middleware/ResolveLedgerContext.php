<?php

namespace App\Http\Middleware;

use App\Support\Ledger\LedgerContext;
use App\Support\Ledger\LedgerContextManager;
use App\Support\Ledger\OwnClaimsOnly;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Settles which ledger a signed-in request is about BEFORE route-model binding runs, so
 * every id in the URL is looked up inside that ledger only.
 *
 *  - Only the session's choice is used. It is changed by POST /ledger/context (the switcher), never by
 *    a GET: a link on another site must not be able to move a person into a different set of books
 *    (EA-3, S-08). A ?context= on a GET is ignored.
 *  - The session's choice is used. If it is stale (the person left that company
 *    since), the session falls back to the personal ledger and says so, rather than showing
 *    nothing or, worse, someone else's data.
 *  - A person who may see only their own claims in that ledger is kept to those pages (OwnClaimsOnly).
 */
class ResolveLedgerContext
{
    public function __construct(private readonly LedgerContextManager $contexts) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        if ($this->contexts->resolve($user, $this->contexts->stored()) === null) {
            $this->contexts->remember(LedgerContext::personal($user));
            $request->session()->flash('status', "You no longer have access to that company's ledger, so your personal ledger is showing.");
        }

        return OwnClaimsOnly::refusal($request, $user) ?? $next($request);
    }
}
