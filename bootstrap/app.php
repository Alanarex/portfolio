<?php

use App\Http\Controllers\HealthController;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsureAdministrator;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetAdminLocale;
use App\Support\PreferredLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Outside the web group on purpose: no session, cookie or cache dependency,
            // so /health still answers (503) when Redis or the database is down.
            Route::get('/health', HealthController::class)->name('health');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Production traffic only reaches PHP through Caddy → Nginx on the private Docker network,
        // and Caddy replaces any client-supplied X-Forwarded-* headers.
        $middleware->trustProxies(at: '*');
        $middleware->append(AssignRequestId::class);
        $middleware->append(SecurityHeaders::class);
        // Cookie de langue lu et écrit par le sélecteur FR/EN (JavaScript) : valeur fr|en, sans donnée personnelle.
        $middleware->encryptCookies(except: [PreferredLocale::COOKIE]);
        $middleware->web(append: [HandleInertiaRequests::class, 'throttle:web-global']);
        $middleware->alias([
            'admin' => EnsureAdministrator::class,
            'admin.locale' => SetAdminLocale::class,
        ]);
        // Check the administrator before route model binding, so a non-administrator gets 403
        // for every dashboard URL and cannot tell existing record ids from missing ones (404).
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureAdministrator::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // No-op until SENTRY_LARAVEL_DSN is set in the server .env.
        Integration::handles($exceptions);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
