<?php

namespace Dot\Connect\Http\Middleware;

use Closure;
use Dot\Connect\Exceptions\PassRejected;
use Dot\Connect\Jwt\Pass;
use Dot\Connect\Jwt\PassVerifier;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards a route another platform (or InfoDot) calls: `dotconnect.pass:documents.read` lets a request through only
 * with a valid pass that carries every scope named. `person` as a parameter also requires that the pass is for a
 * person. The verified pass is on the request as the `dotconnect.pass` attribute. With the package switched off the
 * route does not exist (404).
 */
class RequirePass
{
    public function __construct(private PassVerifier $verifier) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next, string ...$requirements): Response
    {
        abort_unless(Connect::enabled(), 404);

        $bearer = (string) $request->bearerToken();

        if ($bearer === '') {
            return $this->refuse(401, 'invalid_token');
        }

        try {
            $pass = $this->verifier->verify($bearer);
        } catch (PassRejected $e) {
            Log::warning('Dot Connect: a pass was refused.', ['reason' => $e->getMessage(), 'path' => $request->path()]);

            return $this->refuse(401, 'invalid_token');
        }

        foreach ($requirements as $requirement) {
            if ($requirement === 'person' ? ! $pass->isForPerson() : ! $pass->allows($requirement)) {
                Log::warning('Dot Connect: a pass did not carry what the route needs.', ['caller' => $pass->caller, 'needs' => $requirement, 'path' => $request->path()]);

                return $this->refuse(403, 'insufficient_scope');
            }
        }

        $request->attributes->set('dotconnect.pass', $pass);

        return $next($request);
    }

    public static function pass(Request $request): Pass
    {
        $pass = $request->attributes->get('dotconnect.pass');
        abort_unless($pass instanceof Pass, 401);

        return $pass;
    }

    private function refuse(int $status, string $error): Response
    {
        return response()->json(['error' => $error], $status, ['WWW-Authenticate' => 'Bearer error="'.$error.'"', 'Cache-Control' => 'no-store']);
    }
}
