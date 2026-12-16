<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Projects\Models\Project;
use Tests\TestCase;

/**
 * Frontière du tableau de bord : chaque route /dashboard, présente ou future, doit refuser
 * un visiteur anonyme et un utilisateur connecté qui n'est pas l'administrateur.
 */
final class AdminBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_dashboard_route_is_behind_auth_and_admin_middleware(): void
    {
        $routes = $this->dashboardRoutes();
        self::assertNotEmpty($routes);

        foreach ($routes as $route) {
            $middleware = $route->gatherMiddleware();
            self::assertContains('auth', $middleware, $route->uri().' sans middleware auth');
            self::assertContains('admin', $middleware, $route->uri().' sans middleware admin');
        }
    }

    public function test_guests_are_redirected_to_login_on_every_dashboard_route(): void
    {
        foreach ($this->requests() as [$method, $uri]) {
            $response = $this->call($method, $uri);
            self::assertTrue($response->isRedirect(url('/login')), "{$method} {$uri} : {$response->getStatusCode()}");
        }
    }

    public function test_non_administrators_are_forbidden_on_every_dashboard_route(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version]);

        foreach ($this->requests() as [$method, $uri]) {
            $response = $this->call($method, $uri);
            // 404 accepté : la liaison de modèle peut répondre avant le contrôle d'accès, sans rien révéler.
            self::assertContains($response->getStatusCode(), [403, 404], "{$method} {$uri} : {$response->getStatusCode()}");
        }
    }

    public function test_dashboard_responses_are_never_cached_and_carry_a_request_id(): void
    {
        $admin = User::factory()->administrator()->create();

        $response = $this->actingAs($admin)
            ->withSession(['auth_version' => $admin->auth_version])
            ->get('/dashboard');

        $response->assertOk();
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertTrue(Str::isUuid((string) $response->headers->get('X-Request-Id')));
    }

    public function test_each_response_gets_its_own_request_id_and_ignores_a_client_supplied_one(): void
    {
        $first = $this->get('/robots.txt', ['X-Request-Id' => 'injected-by-client']);
        $second = $this->get('/robots.txt');

        $firstId = (string) $first->headers->get('X-Request-Id');
        self::assertTrue(Str::isUuid($firstId));
        self::assertNotSame($firstId, $second->headers->get('X-Request-Id'));
    }

    public function test_the_project_edit_page_loads_an_existing_project_and_404s_on_unknown_ids(): void
    {
        $admin = User::factory()->administrator()->create();
        $project = Project::factory()->create();
        $this->actingAs($admin)->withSession(['auth_version' => $admin->auth_version]);

        $this->get("/dashboard/projects/{$project->id}/edit")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Projects/Edit')
                ->where('isNew', false)
                ->where('project.id', $project->id)
                ->where('project.slug', $project->slug)
                ->has('media')
                ->has('options'));

        $this->get('/dashboard/projects/999999/edit')->assertNotFound();
    }

    /** @return list<Route> */
    private function dashboardRoutes(): array
    {
        return array_values(array_filter(
            RouteFacade::getRoutes()->getRoutes(),
            static fn (Route $route): bool => $route->uri() === 'dashboard' || str_starts_with($route->uri(), 'dashboard/'),
        ));
    }

    /** @return list<array{0: string, 1: string}> */
    private function requests(): array
    {
        $requests = [];
        foreach ($this->dashboardRoutes() as $route) {
            $method = collect($route->methods())->reject(fn (string $m): bool => $m === 'HEAD')->first();
            // Respecte les contraintes where() pour que la route corresponde (ex. {handle} = 32 hexa).
            $uri = '/'.preg_replace_callback('/\{([^}?]+)\??\}/', static fn (array $m): string => isset($route->wheres[$m[1]])
                ? str_repeat('a', 32)
                : '1', $route->uri());
            $requests[] = [$method, $uri];
        }

        return $requests;
    }
}
