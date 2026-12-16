<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
