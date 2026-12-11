<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Exceptions\ClaimRequired;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Models\Team;
use App\Models\User;
use App\Services\InfoDot\IdentityClient;
use App\Services\InfoDot\InfoDotUnavailable;
use App\Support\CentralSignIn;
use App\Support\EntitlementRefusal;
use App\Support\Ledger\LedgerContextManager;
use Dot\SsoClient\Support\ClaimService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class EcosystemAuthController extends Controller
{
    /** A GET (an old link with the token in the URL) is not honoured: the token is never read. */
    public function legacy(): RedirectResponse
    {
        return redirect()->to(CentralSignIn::login());
    }

    /**
     * Sign-in from InfoDot. The token arrives in the POST body of a form InfoDot's launch page posts here, so it
     * is never in a URL (address bar, history, access logs, Referer). A refused sign-in lands on the plain login
     * page: the credential is not shown, echoed, flashed or logged. A GET with ?token= is no longer honoured
     * (the route sends it to the login page), and a token in the query string of a POST is ignored.
     */
    public function handle(Request $request): Response
    {
        if ($request->isMethod('post') && ! $this->postedFromInfoDot($request)) {
            return $this->refused();
        }

        try {
            return app()->call([$this, 'redeem'], ['request' => $request]);
        } catch (HttpExceptionInterface $e) {
            return $this->refused($e->getStatusCode() === 503);
        }
    }

    /**
     * Login CSRF: a form on another site could sign a visitor in as someone else (the attacker's own valid
     * token). A browser names the page that posted a cross-site form in Origin, so only InfoDot's launch page,
     * on this app's parent domain (tasks.infodot.co.za -> infodot.co.za), is accepted.
     */
    private function postedFromInfoDot(Request $request): bool
    {
        $origin = (string) $request->headers->get('Origin', '');
        $host = $origin !== '' && $origin !== 'null'
            ? parse_url($origin, PHP_URL_HOST)
            : parse_url((string) $request->headers->get('Referer', ''), PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return in_array($request->headers->get('Sec-Fetch-Site'), ['same-origin', 'same-site'], true);
        }

        $host = strtolower($host);

        // When this app knows InfoDot's address, exactly that origin is accepted, not a sibling subdomain.
        $infodot = parse_url((string) config('ecosystem.infodot.redeem_url', ''), PHP_URL_HOST);

        if (is_string($infodot) && $infodot !== '') {
            return $host === strtolower($infodot);
        }

        // An app without that setting falls back to its own parent domain.
        $self = strtolower($request->getHost());
        $parent = str_contains($self, '.') ? substr($self, strpos($self, '.') + 1) : $self;

        return $host === $self || $host === $parent || str_ends_with($host, '.'.$parent);
    }

    /**
     * A launch from InfoDot for a chosen company (a process step's "create an invoice", a company's own launch button) opens that
     * company's books, not the personal ledger. InfoDot names the company only when the launch chose it (`chosen_team_uuid`), so
     * a plain sign-in keeps the earlier behaviour. Nothing is opened unless the company is one of this person's companies here and
     * InfoDot says it holds this platform; anything else leaves the ledger as it was.
     *
     * @param  array<string, mixed>|null  $identity
     */
    private function openChosenCompany(User $user, ?array $identity): void
    {
        $uuid = $identity['chosen_team_uuid'] ?? null;

        if (! is_string($uuid) || $uuid === '') {
            return;
        }

        $entry = collect($identity['teams'] ?? [])->first(fn ($team) => is_array($team) && ($team['uuid'] ?? null) === $uuid);

        if (! is_array($entry) || ($entry['personal'] ?? false) !== false || ($entry['entitled'] ?? null) !== true) {
            return;
        }

        $team = Team::where('infodot_team_uuid', $uuid)->first();
        $contexts = app(LedgerContextManager::class);
        $context = $team instanceof Team ? $contexts->resolve($user, $team->id) : null;

        if ($context !== null && $context->isCompany()) {
            $contexts->remember($context);
        }
    }

    private function refused(bool $unavailable = false): RedirectResponse
    {
        return redirect('/login', 303)->with('status', $unavailable
            ? 'Sign-in through InfoDot is unavailable right now. Please try again in a moment.'
            : 'We could not sign you in through InfoDot. Please open this app again from InfoDot.');
    }

    public function redeem(Request $request, IdentityClient $infoDot, ProvisionUserFromInfoDot $provision, SyncTeamsFromInfoDot $syncTeams): Response
    {
        $token = $request->post('token');

        // A missing, empty or array token (?token[]=x) is a plain refusal, never a 500.
        abort_unless(is_string($token) && $token !== '', 403);

        $user = $this->userFromLocalToken($token);
        $identity = null;

        // Production gives each Dot app its own database, so InfoDot's token is not
        // in ours: ask InfoDot to prove it.
        if (! $user && $infoDot->enabled()) {
            try {
                $identity = $infoDot->redeem($token);
            } catch (InfoDotUnavailable) {
                abort(503, 'Sign-in through InfoDot is unavailable right now. Please try again in a moment.');
            }

            // R-50: InfoDot marks each company with whether it holds this platform. When it says none does, nobody
            // is signed in and nothing is created: the person gets the plain page that says so.
            if ($identity && ($refusal = $this->nothingEntitled($identity)) !== null) {
                return EntitlementRefusal::response($refusal['reason'], $refusal['company']);
            }

            try {
                $user = $identity ? $provision($identity) : null;
            } catch (ClaimRequired $claim) {
                // R-54: an unverified or unlinked local account holds this address. Its password is NOT replaced and nothing is
                // signed in; the person proves the address with a code first (the shared package's claim flow).
                $raw = $request->post('redirect');

                return app(ClaimService::class)->begin(
                    $request,
                    $claim->user,
                    $claim->claims,
                    $this->safeRedirect($raw) !== null ? (string) $raw : null,
                    '',
                );
            }

            if ($user && $identity) {
                $syncTeams($user, $identity);
            }
        }

        abort_if(! $user, 403);

        Auth::login($user);
        $request->session()->regenerate();

        // R-50: what InfoDot said about the person's personal workspace for this platform, kept with the sign-in so
        // the personal ledger is not a way round the company's entitlement. No key: nothing is remembered.
        $personal = collect($identity['teams'] ?? [])->first(fn ($t) => is_array($t) && ($t['personal'] ?? false) === true);

        if (is_array($personal) && array_key_exists('entitled', $personal)) {
            $request->session()->put(EnsureCompanyEntitled::PERSONAL, $personal['entitled'] === true);
        } else {
            $request->session()->forget(EnsureCompanyEntitled::PERSONAL);
        }

        $this->openChosenCompany($user, $identity);

        return redirect($this->safeRedirect($request->post('redirect')) ?? route('dashboard'));
    }

    /**
     * The reason and company to name when InfoDot answered and no company in the answer holds this platform. Null
     * when at least one does, or when any company comes without the `entitled` key (an InfoDot from before R-50,
     * where absence is not a refusal).
     *
     * @param  array<string, mixed>  $identity
     * @return array{reason: string, company: ?string}|null
     */
    private function nothingEntitled(array $identity): ?array
    {
        $teams = collect($identity['teams'] ?? [])->filter(fn ($t) => is_array($t))->values();

        if ($teams->isEmpty() || $teams->contains(fn ($t) => ! array_key_exists('entitled', $t) || $t['entitled'] === true)) {
            return null;
        }

        // Speak about the company the person was working in at InfoDot, else their first real company.
        $active = $identity['current_team_uuid'] ?? null;
        $about = $teams->first(fn ($t) => $active !== null && ($t['uuid'] ?? null) === $active && ! ($t['personal'] ?? false))
            ?? $teams->first(fn ($t) => ! ($t['personal'] ?? false))
            ?? $teams->first();

        return [
            'reason' => is_string($about['access'] ?? null) ? $about['access'] : '',
            'company' => ($about['personal'] ?? false) || ! is_string($about['name'] ?? null) ? null : $about['name'],
        ];
    }

    /**
     * A deep link from InfoDot may name a page to open. Only a single-slash, same-site path is
     * honoured: no scheme or host, no '//' or backslash (browsers read those as another site),
     * no '..' and no control characters, also after percent-decoding. Anything else is ignored.
     */
    private function safeRedirect(mixed $redirect): ?string
    {
        if (! is_string($redirect) || ! preg_match('#^/[A-Za-z0-9/_\-.~%?=&+,:\#]*$#', $redirect)) {
            return null;
        }

        foreach ([$redirect, rawurldecode($redirect)] as $candidate) {
            if (! str_starts_with($candidate, '/') || str_contains($candidate, '//') || str_contains($candidate, '..') || str_contains($candidate, '\\') || preg_match('/[\x00-\x1F\x7F]/', $candidate)) {
                return null;
            }
        }

        return $redirect;
    }

    /** A token minted in a database we share (the original design): found, checked, spent. */
    private function userFromLocalToken(string $token): ?User
    {
        // Sanctum looks the id part up as a bigint; a non-numeric id ('|', 'x|y') is a database error on PostgreSQL, not a miss.
        // The id part must be a number that fits the column: PostgreSQL also refuses a bigint that is too large (more than 18 digits is never an id).
        if (str_contains($token, '|')) {
            $id = strstr($token, '|', true);

            if (! ctype_digit($id) || strlen($id) > 18) {
                return null;
            }
        }

        $accessToken = PersonalAccessToken::findToken($token);

        if (
            ! $accessToken
            || ! $accessToken->can('ecosystem:read')
            || ($accessToken->expires_at && $accessToken->expires_at->isPast())
        ) {
            return null;
        }

        $user = $accessToken->tokenable;
        $accessToken->delete();

        return $user instanceof User ? $user : null;
    }
}
