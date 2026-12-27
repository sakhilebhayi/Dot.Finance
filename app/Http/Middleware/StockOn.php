<?php

namespace App\Http\Middleware;

use App\Models\Purchases\StockItem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Stock is not there at all until it is switched on (config/purchases.php). Read on every request, so it works with cached routes. */
class StockOn
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(StockItem::enabled(), 404);

        return $next($request);
    }
}
