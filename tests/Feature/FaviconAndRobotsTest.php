<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Projects\Models\Project;
use Tests\TestCase;

final class FaviconAndRobotsTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_pages_expose_light_and_dark_favicons(): void
    {
        $this->get('/fr')
            ->assertOk()
            ->assertSee('favicons/light/favicon-32x32.png', false)
            ->assertSee('media="(prefers-color-scheme: light)"', false)
            ->assertSee('favicons/dark/favicon-32x32.png', false)
            ->assertSee('media="(prefers-color-scheme: dark)"', false)
            ->assertSee('rel="apple-touch-icon"', false)
            ->assertSee('rel="manifest"', false);
    }

    public function test_every_referenced_icon_file_exists_and_is_not_empty(): void
    {
        $files = [
            'favicon.ico',
            'apple-touch-icon.png',
            'site.webmanifest',
            'favicons/favicon-48x48.png',
            'favicons/android-chrome-192x192.png',
            'favicons/android-chrome-512x512.png',
            'favicons/light/favicon-16x16.png',
            'favicons/light/favicon-32x32.png',
            'favicons/dark/favicon-16x16.png',
            'favicons/dark/favicon-32x32.png',
        ];

        foreach ($files as $file) {
            self::assertFileExists(public_path($file));
            self::assertGreaterThan(0, filesize(public_path($file)), $file.' is empty');
        }

        $manifest = json_decode((string) file_get_contents(public_path('site.webmanifest')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($manifest['icons'] as $icon) {
            self::assertFileExists(public_path(ltrim((string) $icon['src'], '/')));
        }
    }

    public function test_robots_is_served_by_the_application_not_a_static_file(): void
    {
        // A static public/robots.txt would shadow the route and hide the Sitemap line.
        self::assertFileDoesNotExist(public_path('robots.txt'));

        $this->get('/robots.txt')
            ->assertOk()
            ->assertSee('Sitemap: '.route('portfolio.sitemap'), false)
            ->assertSee('Disallow: /dashboard', false);
    }

    public function test_robots_names_ai_crawlers_with_the_same_rules(): void
    {
        $body = (string) $this->get('/robots.txt')->assertOk()->assertHeader('Cache-Control')->getContent();

        foreach (['GPTBot', 'OAI-SearchBot', 'ClaudeBot', 'PerplexityBot', 'Google-Extended'] as $agent) {
            self::assertStringContainsString('User-agent: '.$agent, $body);
        }
        // Deux groupes (* et robots IA), chacun avec ses propres règles.
        self::assertSame(2, substr_count($body, 'Disallow: /dashboard'));
        self::assertSame(2, substr_count($body, 'Disallow: /reset-password'));
    }

    public function test_sitemap_alternates_include_x_default_in_french(): void
    {
        $this->get('/sitemap.xml')
            ->assertOk()
            ->assertSee('hreflang="x-default" href="'.route('portfolio.home', ['locale' => 'fr']).'"', false);
    }

    public function test_llms_txt_lists_public_pages_in_both_languages(): void
    {
        $this->get('/llms.txt')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/markdown; charset=UTF-8')
            ->assertSee('# '.__('portfolio.meta.home_title', [], 'fr'), false)
            ->assertSee(route('portfolio.home', ['locale' => 'fr']), false)
            ->assertSee(route('portfolio.projects.index', ['locale' => 'en']), false)
            ->assertDontSee('/dashboard', false);
    }

    public function test_favicons_follow_google_search_requirements(): void
    {
        $this->get('/fr')
            ->assertOk()
            ->assertSee('<link rel="icon" href="'.asset('favicon.ico').'" sizes="any">', false)
            ->assertSee('<link rel="icon" type="image/png" sizes="48x48" href="'.asset('favicons/favicon-48x48.png').'">', false)
            ->assertSee('<link rel="icon" type="image/png" sizes="192x192"', false);

        $size = getimagesize(public_path('favicons/favicon-48x48.png'));
        self::assertSame([48, 48], [$size[0], $size[1]]);

        // L'ICO embarque une image 48 px et /favicon.ico répond sans redirection.
        $ico = (string) file_get_contents(public_path('favicon.ico'));
        $entries = unpack('v', substr($ico, 4, 2))[1];
        $widths = [];
        for ($i = 0; $i < $entries; $i++) {
            $widths[] = ord($ico[6 + $i * 16]);
        }
        self::assertContains(48, $widths);
    }

    public function test_robot_files_are_stateless_and_cacheable(): void
    {
        foreach (['/robots.txt', '/sitemap.xml', '/llms.txt'] as $path) {
            $response = $this->get($path)->assertOk();

            self::assertSame([], $response->headers->getCookies(), $path.' ne doit poser aucun cookie');
            self::assertStringContainsString('public', (string) $response->headers->get('Cache-Control'), $path);
            self::assertStringNotContainsString('X-Inertia', (string) $response->headers->get('Vary'), $path);
        }
    }

    public function test_sitemap_lastmod_uses_the_real_project_update_date(): void
    {
        Carbon::setTestNow('2026-10-03 09:15:00');
        $project = Project::factory()->create(['slug' => 'dated-project', 'publication_status' => 'published', 'published_at' => now()]);
        $project->translations()->create(['locale' => 'fr', 'title' => 'Projet daté', 'summary' => 'Résumé', 'role' => 'Développeur', 'seo_title' => null, 'seo_description' => null]);
        Carbon::setTestNow();

        $body = (string) $this->get('/sitemap.xml')->assertOk()->getContent();

        $projectUrl = route('portfolio.projects.show', ['locale' => 'fr', 'slug' => 'dated-project']);
        self::assertMatchesRegularExpression('#<loc>'.preg_quote($projectUrl, '#').'</loc>\s*<lastmod>2026-10-03T09:15:00\+00:00</lastmod>#', $body);
        // L'index des projets FR prend la date du projet le plus récent ; les pages légales n'ont pas de date inventée.
        self::assertMatchesRegularExpression('#<loc>'.preg_quote(route('portfolio.projects.index', ['locale' => 'fr']), '#').'</loc>\s*<lastmod>2026-10-03#', $body);
        self::assertDoesNotMatchRegularExpression('#<loc>'.preg_quote(route('portfolio.legal', ['locale' => 'fr']), '#').'</loc>\s*<lastmod>#', $body);
        self::assertStringNotContainsString(now()->toDateString(), $body);
    }
}
