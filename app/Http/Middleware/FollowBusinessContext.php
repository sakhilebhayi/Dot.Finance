<?php

namespace App\Http\Middleware;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\User;
use App\Support\Ledger\EntitledCompany;
use App\Support\Ledger\LedgerContext;
use App\Support\Ledger\LedgerContextManager;
use Closure;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-81: while a person works here, their companies, roles and access follow InfoDot within about a minute, instead of
 * only at sign-in.
 *
 * Does nothing unless DOTCONNECT_ENABLED is on and the account is linked to InfoDot. It runs after the active ledger is
 * settled and before the company check: a person who has just lost the company whose books were open is moved to their
 * personal ledger and told so, exactly as ResolveLedgerContext does for a stale choice.
 *
 * When InfoDot cannot be reached, its last answer is used for fifteen minutes. After that a company's books are not
 * opened until InfoDot answers again (R-81 decision 4: Dot.Finance fails closed); the personal ledger carries on,
 * because no company's membership decides who may open it. Switching ledger and the person's own account stay
 * reachable. A person InfoDot has suspended is signed out.
 */
class FollowBusinessContext
{
    /** Reachable while a company's books are held closed: the ways out, and the person's own account. */
    private const ALWAYS = ['ledger.context.switch', 'current-team.update', 'profile.show', 'terms.show', 'policy.show'];

    public function __construct(
        private readonly FollowInfoDotContext $follow,
        private readonly LedgerContextManager $contexts,
        private readonly EntitledCompany $companies,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! Connect::enabled() || ! $user instanceof User || blank($user->infodot_user_uuid)) {
            return $next($request);
        }

        try {
            $outcome = ($this->follow)($user);
        } catch (ConnectUnavailable $e) {
            return $this->unknown($request, $next, $user, $e);
        }

        if ($outcome === FollowInfoDotContext::ENDED) {
            return $this->signOut($request);
        }

        if ($outcome === FollowInfoDotContext::APPLIED && $this->contexts->resolve($user, $this->contexts->stored()) === null) {
            $this->contexts->remember(LedgerContext::personal($user));
            $request->session()->flash('status', "You no longer have access to that company's ledger, so your personal ledger is showing.");
        }

        return $next($request);
    }

    private function unknown(Request $request, Closure $next, User $user, ConnectUnavailable $e): Response
    {
        // A missing setting on this server is ours to fix and says nothing about the person: carry on as before Connect.
        if ($e->reason === 'not_configured') {
            Log::warning('Dot Connect is on but not configured; the business context is not being followed.');

            return $next($request);
        }

        $team = $request->routeIs(...self::ALWAYS) ? null : $this->companies->for($request, $user);

        if ($team === null || blank($team->infodot_team_uuid)) {
            return $next($request);
        }

        Log::warning('Dot Connect: no recent answer from InfoDot; a company ledger is held closed.', ['reason' => $e->reason, 'team_id' => $team->id]);

        $message = 'Dot.Finance cannot confirm your access to '.$team->name.' right now, so its books are closed for the moment. Nothing has been deleted or changed. Please try again in a minute.';

        // Livewire discards a non-redirect response from a persistent middleware, so its updates get a real error status too.
        if ($request->expectsJson() || $request->headers->has('X-Livewire') || $request->is('livewire/*')) {
            return response()->json(['message' => $message, 'reason' => 'access_unconfirmed'], 503)
                ->header('Retry-After', '60')->header('Cache-Control', 'no-store, private');
        }

        return response()->view('errors.platform-unavailable', ['message' => $message], 503)
            ->header('Cache-Control', 'no-store, private')->header('Retry-After', '60');
    }

    private function signOut(Request $request): Response
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if ($request->expectsJson() || $request->headers->has('X-Livewire')) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->route('login');
    }
}
