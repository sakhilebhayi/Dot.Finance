<?php

namespace App\Http\Middleware;

use App\Services\Licences\LicenceSignature;
use App\Services\Paystack\PaystackGateway;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate for InfoDot's signed gig escrow calls (R-76). Order: feature switch (503 unless GIG_ESCROW_ENABLED), size cap (413),
 * signature (401, the same generic answer for every cause, and always while GIG_ESCROW_SECRET_INFODOT is unset), then Paystack
 * configured (503). The signature is the licence API's: HMAC-SHA256 over "{timestamp}.{raw body}", 300 s window; a GET signs "".
 * The request body is never logged: the recipients call carries a bank account number.
 */
class VerifyGigEscrowCall
{
    public function __construct(private readonly PaystackGateway $paystack) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (strlen($request->getContent()) > (int) config('gig_escrow.max_body_bytes', 16384)) {
            return response()->json(['error' => 'payload_too_large'], 413);
        }

        // EA-9 (S-1): a signature that names the method and path ("{time}.{METHOD}.{path}.{body}") cannot be replayed against another gig. InfoDot
        // may send either form while it moves over; GIG_ESCROW_REQUIRE_PATH_BINDING=true (once InfoDot signs every call that way) refuses the old one.
        $secret = config('gig_escrow.infodot_secret');
        $tolerance = (int) config('gig_escrow.tolerance_seconds', 300);
        $bound = LicenceSignature::valid($request, $secret, $tolerance, bindPath: true);
        $legacy = ! $bound && ! config('gig_escrow.require_path_binding') && LicenceSignature::valid($request, $secret, $tolerance);

        if (! $bound && ! $legacy) {
            Log::warning('Gig escrow call refused.', ['reason' => 'not configured, or bad or stale signature', 'path' => $request->path()]);

            return response()->json(['error' => 'invalid_request'], 401);
        }

        // Switched off: a correctly signed call from InfoDot is told so. Checked after the signature, so an unsigned caller only ever sees 401.
        if (! config('gig_escrow.enabled')) {
            return response()->json(['error' => 'not_configured'], 503);
        }

        if (! $this->paystack->enabled()) {
            return response()->json(['error' => 'not_configured'], 503);
        }

        return $next($request);
    }
}
