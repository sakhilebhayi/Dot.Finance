<?php

namespace Dot\Connect\Http\Middleware;

use Closure;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * The business a person chooses in this platform's own switcher follows them to every other platform (R-81 phase 3).
 *
 * It watches only the routes named in `dotconnect.business_choice.routes` (the platform's switch), and only acts
 * when the switch went through. After the answer has been sent it tells InfoDot which business the person is now in.
 * InfoDot decides whether to take it; if it does not, or cannot be reached, the switch here stands and nothing else
 * happens. A platform that keeps its people or companies under other names says so in the same config entry.
 */
class ReportBusinessChoice
{
    public function __construct(private PersonContext $people) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $routes = (array) config('dotconnect.business_choice.routes', []);

        if ($routes === [] || ! Connect::enabled() || ! $request->routeIs(...$routes) || $response->getStatusCode() >= 400) {
            return;
        }

        $user = $request->user();
        $person = $user?->{(string) config('dotconnect.business_choice.person', 'infodot_user_uuid')};
        $company = $user?->currentTeam?->{(string) config('dotconnect.business_choice.company', 'infodot_team_uuid')};

        if (! is_string($person) || $person === '' || ! is_string($company) || $company === '') {
            return;
        }

        if (! $this->people->choose($person, $company)) {
            Log::notice('Dot Connect: InfoDot did not record the business chosen here.', ['platform' => Connect::platform()]);
        }
    }
}
