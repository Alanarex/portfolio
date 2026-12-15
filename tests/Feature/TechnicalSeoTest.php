<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\Projects\Models\MediaAsset;
use Modules\Projects\Models\Project;
use Tests\TestCase;

final class TechnicalSeoTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_single_language_case_study_declares_only_itself_but_keeps_the_language_switch(): void
    {
        $this->project('solo-case', ['fr']);

        $html = (string) $this->get('/fr/projects/solo-case')->assertOk()->getContent();
        $head = $this->headOf($html);
        $self = url('/fr/projects/solo-case');

        self::assertStringNotContainsString('hreflang="en"', $head);
        self::assertStringContainsString('hreflang="fr" href="'.$self.'"', $head);
        self::assertStringContainsString('hreflang="x-default" href="'.$self.'"', $head);
        self::assertStringNotContainsString('og:locale:alternate', $html);
        // Le sélecteur de langue retombe toujours sur la liste des projets anglais.
        self::assertStringContainsString('class="lang-switch" href="'.url('/en/projects').'"', $html);
    }

    public function test_a_bilingual_case_study_declares_reciprocal_hreflang(): void
    {
        $this->project('duo-case', ['fr', 'en']);

        foreach (['/fr/projects/duo-case', '/en/projects/duo-case'] as $uri) {
            $head = $this->headOf((string) $this->get($uri)->assertOk()->getContent());
            self::assertStringContainsString('hreflang="fr" href="'.url('/fr/projects/duo-case').'"', $head);
            self::assertStringContainsString('hreflang="en" href="'.url('/en/projects/duo-case').'"', $head);
            self::assertStringContainsString('hreflang="x-default" href="'.url('/fr/projects/duo-case').'"', $head);
        }
    }

    public function test_sitemap_has_lastmod_for_projects_and_x_default_only_for_translated_pages(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->project('duo-case', ['fr', 'en']);
        $this->project('solo-case', ['fr']);
        Carbon::setTestNow();

        $xml = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $doc = simplexml_load_string($xml);
        self::assertNotFalse($doc);
        $doc->registerXPathNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $doc->registerXPathNamespace('x', 'http://www.w3.org/1999/xhtml');

        $duo = $doc->xpath('//s:url[s:loc="'.url('/fr/projects/duo-case').'"]')[0];
        self::assertStringStartsWith('2026-12-01T10:00:00', (string) $duo->children('http://www.sitemaps.org/schemas/sitemap/0.9')->lastmod);
        self::assertCount(3, $duo->children('http://www.w3.org/1999/xhtml')->link);

        $solo = $doc->xpath('//s:url[s:loc="'.url('/fr/projects/solo-case').'"]')[0];
        $soloLinks = [];
        foreach ($solo->children('http://www.w3.org/1999/xhtml')->link as $link) {
            $soloLinks[(string) $link->attributes()['hreflang']] = (string) $link->attributes()['href'];
        }
        self::assertSame(['fr' => url('/fr/projects/solo-case'), 'x-default' => url('/fr/projects/solo-case')], $soloLinks);

        $home = $doc->xpath('//s:url[s:loc="'.url('/fr').'"]')[0];
        $links = [];
        foreach ($home->children('http://www.w3.org/1999/xhtml')->link as $link) {
            $attributes = $link->attributes();
            $links[(string) $attributes['hreflang']] = (string) $attributes['href'];
        }
        self::assertSame(['fr' => url('/fr'), 'en' => url('/en'), 'x-default' => url('/fr')], $links);

        $index = $doc->xpath('//s:url[s:loc="'.url('/fr/projects').'"]')[0];
        self::assertStringStartsWith('2026-12-01T10:00:00', (string) $index->children('http://www.sitemaps.org/schemas/sitemap/0.9')->lastmod);
    }

    public function test_default_share_image_is_a_large_jpeg_with_dimensions(): void
    {
        $head = $this->headOf((string) $this->get('/en')->assertOk()->getContent());

        self::assertStringContainsString('property="og:type" content="website"', $head);
        self::assertStringContainsString('property="og:image" content="'.asset('assets/brand/og-image-1200x630.jpg').'"', $head);
        self::assertStringContainsString('property="og:image:width" content="1200"', $head);
        self::assertStringContainsString('property="og:image:height" content="630"', $head);
        self::assertFileExists(public_path('assets/brand/og-image-1200x630.jpg'));
        self::assertSame([1200, 630], array_slice((array) getimagesize(public_path('assets/brand/og-image-1200x630.jpg')), 0, 2));
    }

    public function test_case_study_shares_its_cover_as_an_article_and_is_described_as_a_creative_work(): void
    {
        $project = $this->project('cover-case', ['fr']);
        $asset = MediaAsset::query()->create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'kind' => 'image',
            'disk' => 'local',
            'path' => 'projects/cover-case/cover.png',
            'original_filename' => 'cover.png',
            'mime_type' => 'image/png',
            'extension' => 'png',
            'size_bytes' => 68,
            'checksum_sha256' => str_repeat('a', 64),
            'width' => 1600,
            'height' => 900,
            'is_public' => true,
            'sort_order' => 10,
        ]);
        $asset->translations()->create(['locale' => 'fr', 'alt_text' => 'Écran principal', 'caption' => null]);

        $html = (string) $this->get('/fr/projects/cover-case')->assertOk()->getContent();
        $head = $this->headOf($html);
        $cover = url('/fr/media/'.$asset->uuid);

        self::assertStringContainsString('property="og:type" content="article"', $head);
        self::assertStringContainsString('property="og:image" content="'.$cover.'"', $head);
        self::assertStringContainsString('property="og:image:width" content="1600"', $head);
        self::assertStringContainsString('property="article:modified_time"', $head);

        self::assertSame(1, preg_match('#<script type="application/ld\+json">(.+?)</script>#s', $html, $m));
        $graph = json_decode($m[1], true, flags: JSON_THROW_ON_ERROR)['@graph'];
        $work = collect($graph)->firstWhere('@type', 'CreativeWork');
        $page = collect($graph)->firstWhere('@type', 'WebPage');

        self::assertIsArray($work);
        self::assertSame('cover-case', $work['name']);
        self::assertSame($cover, $work['image']);
        self::assertSame('Laravel, PHP', $work['keywords']);
        self::assertSame('2025', $work['dateCreated']);
        self::assertArrayHasKey('dateModified', $work);
        self::assertSame(['@id' => $work['@id']], $page['mainEntity']);
        self::assertSame(['@id' => rtrim(route('portfolio.x-default'), '/').'/#person'], $work['author']);
    }

    private function headOf(string $html): string
    {
        return Str::before($html, '</head>');
    }

    /** @param list<string> $locales */
    private function project(string $slug, array $locales): Project
    {
        $project = Project::factory()->create([
            'slug' => $slug,
            'publication_status' => 'published',
            'published_at' => now(),
        ]);
        foreach ($locales as $locale) {
            $project->translations()->create([
                'locale' => $locale,
                'title' => $slug,
                'summary' => "Public {$locale} summary",
                'role' => 'Developer',
                'seo_title' => null,
                'seo_description' => null,
            ]);
        }

        return $project;
    }
}
