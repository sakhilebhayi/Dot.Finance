<?php

namespace Dot\Connect;

use Dot\Connect\Http\Middleware\ReportBusinessChoice;
use Dot\Connect\Http\Middleware\RequirePass;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Dot Connect, platform side (R-81). The platform keeps its own database, users and permissions. This package gives
 * it the four things every platform otherwise writes for itself: checking a pass InfoDot issued, reading the platform
 * list and a person's business context from InfoDot, asking for a pass to call another platform, and hearing about
 * changes to people and companies.
 *
 * With DOTCONNECT_ENABLED false (the default) every route answers 404 and nothing calls InfoDot, so the package can be
 * merged and deployed with no change in behaviour. The flag is read per request, which also makes the rollback instant.
 */
class DotConnectServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/dotconnect.php', 'dotconnect');
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/dotconnect.php' => config_path('dotconnect.php')], 'dotconnect-config');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        RateLimiter::for('dotconnect', fn (Request $request) => Limit::perMinute(max(1, (int) config('dotconnect.per_minute', 600)))->by('dotconnect:'.$request->ip()));

        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('dotconnect.pass', RequirePass::class);
        // Does nothing unless Connect is on and the request is one of the platform's own switch routes.
        $router->pushMiddlewareToGroup('web', ReportBusinessChoice::class);

        $this->loadRoutesFrom(__DIR__.'/../routes/connect.php');
    }
}
