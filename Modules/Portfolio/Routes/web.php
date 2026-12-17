<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Modules\Portfolio\Http\Controllers\LocaleRedirectController;
use Modules\Portfolio\Http\Controllers\PublicPortfolioController;
use Modules\Portfolio\Http\Controllers\PublicSeoController;

$statelessSeoMiddleware = [
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    StartSession::class,
    ShareErrorsFromSession::class,
    PreventRequestForgery::class,
    HandleInertiaRequests::class,
];

// Racine : 302 vers la langue du visiteur (cookie, puis Accept-Language ; robots → /fr, le x-default).
// Sans HandleInertiaRequests : il réécrit l'en-tête Vary (X-Inertia) et masquerait Accept-Language.
Route::get('/', LocaleRedirectController::class)->withoutMiddleware(HandleInertiaRequests::class)->name('portfolio.x-default');
Route::get('/{path}', LocaleRedirectController::class)
    ->where('path', 'projects|privacy|legal|projects/[a-z0-9]+(?:-[a-z0-9]+)*')
    ->withoutMiddleware(HandleInertiaRequests::class)
    ->name('portfolio.unprefixed');
// Fichiers pour robots : réponses sans état (ni session, ni cookie XSRF, ni Vary X-Inertia), cachables par un CDN.
Route::withoutMiddleware($statelessSeoMiddleware)->group(function (): void {
    Route::get('/sitemap.xml', [PublicSeoController::class, 'sitemap'])->name('portfolio.sitemap');
    Route::get('/robots.txt', [PublicSeoController::class, 'robots'])->name('portfolio.robots');
    Route::get('/llms.txt', [PublicSeoController::class, 'llms'])->name('portfolio.llms');
});

Route::prefix('{locale}')
    ->where(['locale' => 'fr|en'])
    ->group(function (): void {
        Route::get('/', [PublicPortfolioController::class, 'home'])->name('portfolio.home');
        Route::get('/projects', [PublicPortfolioController::class, 'index'])->name('portfolio.projects.index');
        Route::get('/privacy', [PublicPortfolioController::class, 'privacy'])->name('portfolio.privacy');
        Route::get('/legal', [PublicPortfolioController::class, 'legal'])->name('portfolio.legal');
        Route::get('/projects/{slug}', [PublicPortfolioController::class, 'show'])
            ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
            ->name('portfolio.projects.show');
    });
