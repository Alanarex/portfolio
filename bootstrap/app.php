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
        // Production traffic only reaches PHP through Caddy → Nginx on the private Docker network.
        // Caddy rewrites X-Forwarded-For, -Proto and -Host, but passes -Prefix and -Port through from
        // the client: only the first three are trusted, and only from loopback or a private network.
        $middleware->trustProxies(
            at: ['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7'],
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PROTO,
        );
        $middleware->append(AssignRequestId::class);
        $middleware->append(SecurityHeaders::class);
        // Cookie de langue lu et écrit par le sélecteur FR/EN (JavaScript) : valeur fr|en, sans donnée personnelle.
        $middleware->encryptCookies(except: [PreferredLocale::COOKIE]);
        $middleware->web(append: [HandleInertiaRequests::class, 'throttle:web-global']);
        $middleware->alias([
            'admin' => EnsureAdministrator::class,
            'admin.locale' => SetAdminLocale::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // No-op until SENTRY_LARAVEL_DSN is set in the server .env.
        Integration::handles($exceptions);
        $exceptions->shouldRenderJsonWhen(
            // The contact form is sent through fetch: its validation and throttle errors come back as JSON.
            fn (Request $request) => $request->is('api/*') || ($request->is('fr/contact', 'en/contact') && $request->expectsJson()),
        );
    })->create();
