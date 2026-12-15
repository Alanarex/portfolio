<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Walks the real route table, so a dashboard route added later without the
 * administrator middleware fails here even if its module forgot its own test.
 */
final class DashboardRouteInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_inventory_finds_the_dashboard_routes(): void
    {
        $uris = array_map(fn (RoutingRoute $route): string => $route->uri(), $this->dashboardRoutes());

        self::assertGreaterThanOrEqual(30, count($uris));
        foreach (['dashboard', 'dashboard/projects', 'dashboard/settings', 'dashboard/account/password'] as $expected) {
            self::assertContains($expected, $uris);
        }
    }

    public function test_every_dashboard_route_is_behind_auth_and_the_administrator_middleware(): void
    {
        foreach ($this->dashboardRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            $label = implode('|', $route->methods()).' '.$route->uri();

            self::assertContains('web', $middleware, "{$label} must use the web group (session + CSRF).");
            self::assertContains('auth', $middleware, "{$label} must require authentication.");
            self::assertContains('admin', $middleware, "{$label} must require the administrator.");
        }
    }

    public function test_dashboard_mutations_are_never_get_routes(): void
    {
        foreach ($this->dashboardRoutes() as $route) {
            $name = (string) $route->getName();
            if (preg_match('/\.(store|update|destroy|destroy-others|reorder)$/', $name) === 1) {
                self::assertNotContains('GET', $route->methods(), "{$name} changes data and must not answer GET.");
            }
        }
    }

    public function test_a_guest_is_sent_to_the_login_page_from_every_dashboard_route(): void
    {
        $this->assertEveryRoute(function (string $method, string $uri): array {
            $status = $this->call($method, $uri)->assertRedirect('/login')->getStatusCode();

            return [$status, true];
        });
    }

    public function test_a_signed_in_non_administrator_is_forbidden_on_every_dashboard_route(): void
    {
        $user = User::factory()->create();

        $this->assertEveryRoute(function (string $method, string $uri) use ($user): array {
            $status = $this->actingAs($user)
                ->withSession(['auth_version' => $user->auth_version])
                ->call($method, $uri)
                ->getStatusCode();

            return [$status, $status === 403];
        });
    }

    public function test_an_administrator_with_a_stale_session_is_signed_out_of_every_dashboard_route(): void
    {
        $administrator = User::factory()->administrator()->create(['auth_version' => 2]);

        $this->assertEveryRoute(function (string $method, string $uri) use ($administrator): array {
            $response = $this->actingAs($administrator)
                ->withSession(['auth_version' => 1])
                ->call($method, $uri);
            $signedOut = $response->isRedirect(url('/login')) && ! $this->isAuthenticated();

            return [$response->getStatusCode(), $signedOut];
        });
    }

    /**
     * Calls every dashboard route and reports all the failing ones at once.
     *
     * @param  callable(string, string): array{int, bool}  $check  returns [status, passed]
     */
    private function assertEveryRoute(callable $check): void
    {
        $failures = [];
        foreach ($this->dashboardRoutes() as $route) {
            $method = (string) collect($route->methods())->first(fn (string $m): bool => $m !== 'HEAD');
            $uri = '/'.preg_replace_callback(
                '/\{(\w+)\??\}/',
                // Ids that match no record: the middleware must answer before route model binding.
                fn (array $match): string => $match[1] === 'handle' ? str_repeat('a', 32) : '999999',
                $route->uri(),
            );

            $this->app['auth']->forgetGuards();
            [$status, $passed] = $check($method, $uri);
            if (! $passed) {
                $failures[] = "{$method} {$uri} answered {$status}";
            }
        }

        self::assertSame([], $failures);
    }

    /** @return list<RoutingRoute> */
    private function dashboardRoutes(): array
    {
        return self::dashboardRoutesFrom(Route::getRoutes()->getRoutes());
    }

    /**
     * @param  array<int, RoutingRoute>  $routes
     * @return list<RoutingRoute>
     */
    private static function dashboardRoutesFrom(array $routes): array
    {
        return array_values(array_filter(
            $routes,
            fn (RoutingRoute $route): bool => $route->uri() === 'dashboard' || str_starts_with($route->uri(), 'dashboard/'),
        ));
    }
}
