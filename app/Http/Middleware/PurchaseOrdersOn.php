<?php

namespace App\Http\Middleware;

use App\Models\Purchases\PurchaseOrder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Purchase orders are not there at all until they are switched on (config/purchases.php). Read on every request, so it works with cached routes. */
class PurchaseOrdersOn
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(PurchaseOrder::enabled(), 404);

        return $next($request);
    }
}
