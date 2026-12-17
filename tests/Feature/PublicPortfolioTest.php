<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\ContactObfuscator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Career\Contracts\PublicCareerReader;
use Modules\Career\Data\PublicCareerData;
use Modules\Profile\Contracts\PublicProfileReader;
use Modules\Profile\Data\PublicProfileData;
use Modules\Projects\Contracts\PublicProjectReader;
use Modules\Projects\Data\PublicProjectData;
use Modules\Projects\Infrastructure\DatabasePublicProjectReader;
use Modules\Projects\Models\MediaAsset;
use Modules\Projects\Models\Project;
use Modules\Settings\Contracts\PublicSettingsReader;
use Modules\Settings\Data\PublicSettingsData;
use Modules\Skills\Contracts\PublicSkillsReader;
use Modules\Skills\Data\PublicSkillsData;
use Tests\TestCase;

final class PublicPortfolioTest extends TestCase
{
    use RefreshDatabase;

    public function test_french_is_the_x_default_and_the_landing_page_is_html_first(): void
    {
        $project = $this->projectData('portfolio', 'Portfolio V3');
        $this->bindReaders([$project]);

        $this->withHeader('Accept-Language', 'fr-FR')->get('/')->assertStatus(302)->assertRedirect('/fr');

        $response = $this->get('/fr')
            ->assertOk()
            ->assertSee('<html lang="fr"', false)
            ->assertSee('Alaa Khalil')
            ->assertSee('Développeur PHP / Laravel')
            ->assertSee('Portfolio V3')
            ->assertSee('<b>385</b> requêtes SQL à <b>6</b>', false)
            ->assertSee('logo--mark', false)
            ->assertDontSee('Scène interactive en préparation')
            ->assertDontSee('CV bientôt disponible')
            ->assertSee('Manager de Projet Web et Digital')
            ->assertSeeInOrder([
                'Projets à la une',
                'Résultats vérifiés',
                'Mon parcours, étape par étape',
                'Construisons quelque chose d’utile',
            ]);

        self::assertStringNotContainsString('id="portfolio-app"', $response->getContent());
        self::assertStringNotContainsString('Alex Karim', $response->getContent());
    }

    public function test_legal_notice_is_localized_and_listed_in_the_sitemap(): void
    {
        $this->bindReaders([$this->projectData('portfolio', 'Portfolio V3')]);

        $this->get('/fr/legal')->assertOk()->assertSee('Mentions légales')->assertSee('Hébergement');
        $this->get('/en/legal')->assertOk()->assertSee('Legal notice')->assertSee('Hosting');
        $this->get('/fr/legal')->assertSee('/en/legal', false);
        $this->get('/sitemap.xml')->assertOk()->assertSee('/fr/legal', false)->assertSee('/en/legal', false);
    }

    public function test_public_email_is_obfuscated_in_the_html_and_revealed_on_demand(): void
    {
        $this->bindReaders([$this->projectData('portfolio', 'Portfolio V3')]);

        $html = (string) $this->get('/fr')
            ->assertOk()
            ->assertSee('Afficher l’e-mail')
            ->getContent();

        self::assertStringNotContainsString('contact@example.test', $html);
        self::assertStringNotContainsString('mailto:', $html);
        self::assertStringNotContainsString(base64_encode('contact@example.test'), $html);

        self::assertSame(1, preg_match('/data-contact-reveal="([^"]+)"/', $html, $match));
        self::assertSame(
            ['h' => 'mailto:contact@example.test', 'l' => 'contact@example.test'],
            ContactObfuscator::decode(html_entity_decode($match[1])),
        );
    }

    public function test_hero_terminal_embeds_published_data_only_and_degrades_without_javascript(): void
    {
        $this->bindReaders([$this->projectData('portfolio', 'Portfolio V3')]);

        $html = (string) $this->get('/fr')->assertOk()->getContent();

        // Équivalent HTML statique conservé (décoratif) et terminal interactif déclaré en amélioration.
        self::assertStringContainsString('data-terminal', $html);
        self::assertStringContainsString('php artisan about', $html);
        self::assertStringContainsString('for="hero-terminal-input"', $html);
        self::assertSame(1, preg_match('/<form class="terminal__form" hidden/', $html));

        self::assertSame(1, preg_match('#<script type="application/json" data-terminal-data>(.*?)</script>#s', $html, $match));
        $data = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('fr', $data['locale']);
        self::assertSame('Portfolio V3', $data['projects'][0]['title']);
        self::assertSame('Tapez help pour voir les commandes disponibles.', $data['text']['welcome']);
        self::assertArrayHasKey('help', $data['text']['help_desc']);
        self::assertArrayHasKey('ls', $data['text']['help_desc']);
        self::assertNotEmpty($data['alternateUrl']);

        // Aucune coordonnée privée dans les données du terminal.
        self::assertStringNotContainsString('contact@example.test', $match[1]);
        self::assertStringNotContainsString('mailto:', $match[1]);
        self::assertStringNotContainsString('tel:', $match[1]);

        $english = (string) $this->get('/en')->assertOk()->getContent();
        self::assertSame(1, preg_match('#<script type="application/json" data-terminal-data>(.*?)</script>#s', $english, $enMatch));
        $enData = json_decode($enMatch[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('en', $enData['locale']);
        self::assertSame('Type help to see the available commands.', $enData['text']['welcome']);
    }

    public function test_localized_project_index_and_stable_case_study_routes_render_public_data(): void
    {
        $project = $this->projectData('stable-project', 'Projet stable');
        $this->bindReaders([$project]);

        $this->get('/fr/projects')
            ->assertOk()
            ->assertSee('Projet stable')
            ->assertSee('/fr/projects/stable-project', false)
            ->assertSee('Laravel');

        $this->get('/fr/projects/stable-project')
            ->assertOk()
            ->assertSee('Projet stable')
            ->assertSee('Contexte vérifié')
            ->assertSee('Code source')
            ->assertSee('Voir la démo');

        $this->get('/fr/projects/missing-project')->assertNotFound();
        $this->get('/de/projects')->assertNotFound();
    }

    public function test_database_reader_keeps_drafts_and_incomplete_translations_out_of_public_pages(): void
    {
        $published = $this->storedProject('published-project', 'published', ['fr', 'en']);
        $this->storedProject('draft-project', 'draft', ['fr', 'en']);
        $this->storedProject('french-only-project', 'published', ['fr']);
        Cache::clear();
        $this->bindSupportingReaders();
        $this->app->instance(PublicProjectReader::class, new DatabasePublicProjectReader);

        $this->get('/fr/projects')
            ->assertOk()
            ->assertSee($published->slug)
            ->assertSee('french-only-project')
            ->assertDontSee('draft-project');

        $this->get('/en/projects')
            ->assertOk()
            ->assertSee($published->slug)
            ->assertDontSee('french-only-project')
            ->assertDontSee('draft-project');

        $this->get('/fr/projects/draft-project')->assertNotFound();
        $this->get('/en/projects/french-only-project')->assertNotFound();
    }

    public function test_hreflang_only_lists_languages_where_the_project_exists(): void
    {
        $this->storedProject('bilingual-project', 'published', ['fr', 'en']);
        $this->storedProject('french-only-project', 'published', ['fr']);
        Cache::clear();
        $this->bindSupportingReaders();
        $this->app->instance(PublicProjectReader::class, new DatabasePublicProjectReader);

        $this->get('/fr/projects/bilingual-project')
            ->assertOk()
            ->assertSee('hreflang="fr" href="'.url('/fr/projects/bilingual-project').'"', false)
            ->assertSee('hreflang="en" href="'.url('/en/projects/bilingual-project').'"', false)
            ->assertSee('hreflang="x-default" href="'.url('/fr/projects/bilingual-project').'"', false)
            ->assertSee('<meta property="og:type" content="article">', false);

        // Sans version anglaise : pas de hreflang « en » vers la liste des projets (lien non réciproque).
        $this->get('/fr/projects/french-only-project')
            ->assertOk()
            ->assertSee('hreflang="fr" href="'.url('/fr/projects/french-only-project').'"', false)
            ->assertDontSee('rel="alternate" hreflang="en"', false)
            ->assertDontSee('og:locale:alternate', false);
    }

    public function test_project_page_uses_the_seo_title_and_description_entered_in_the_admin(): void
    {
        $tuned = $this->storedProject('seo-tuned-project', 'published', ['fr']);
        $tuned->translations()->where('locale', 'fr')->update([
            'seo_title' => 'Refonte Laravel du back-office — Alaa Khalil',
            'seo_description' => 'Migration d’un back-office métier vers Laravel 12 : API REST, tests automatisés et déploiement continu, livrés en trois mois.',
        ]);
        $this->storedProject('plain-project', 'published', ['fr']);
        Cache::clear();
        $this->bindSupportingReaders();
        $this->app->instance(PublicProjectReader::class, new DatabasePublicProjectReader);

        // Deux passages : le second lit l'entrée de cache, qui doit conserver les champs SEO.
        foreach ([1, 2] as $pass) {
            $this->get('/fr/projects/seo-tuned-project')
                ->assertOk()
                ->assertSee('<title>Refonte Laravel du back-office — Alaa Khalil</title>', false)
                ->assertSee('content="Migration d’un back-office métier vers Laravel 12', false)
                ->assertSee('<meta property="article:modified_time" content="'.now()->format('Y-m-d'), false);
        }

        // Sans champs SEO : titre par défaut ; résumé trop court (< 50 car.) → description générique.
        $this->get('/fr/projects/plain-project')
            ->assertOk()
            ->assertSee('<title>plain-project — Étude de cas | Alaa Khalil</title>', false)
            ->assertSee('<meta name="description" content="'.e(__('portfolio.meta.projects_description', [], 'fr')).'">', false);
    }

    public function test_media_delivery_rechecks_project_publication_locale_and_asset_visibility(): void
    {
        Storage::fake('local');
        $project = $this->storedProject('media-project', 'published', ['fr']);
        $asset = MediaAsset::query()->create([
            'uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'kind' => 'image',
            'disk' => 'local',
            'path' => 'projects/media-project/cover.png',
            'original_filename' => 'private-source-name.png',
            'mime_type' => 'image/png',
            'extension' => 'png',
            'size_bytes' => 68,
            'checksum_sha256' => str_repeat('a', 64),
            'width' => 1,
            'height' => 1,
            'is_public' => true,
            'sort_order' => 10,
        ]);
        $asset->translations()->create(['locale' => 'fr', 'alt_text' => 'Capture publique', 'caption' => null]);
        Storage::disk('local')->put($asset->path, $this->pngContents());

        $this->get("/fr/media/{$asset->uuid}")
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control');
        $this->get("/en/media/{$asset->uuid}")->assertNotFound();

        $asset->is_public = false;
        $asset->save();
        $this->get("/fr/media/{$asset->uuid}")->assertNotFound();

        $asset->is_public = true;
        $asset->save();
        $project->publication_status = 'draft';
        $project->save();
        $this->get("/fr/media/{$asset->uuid}")->assertNotFound();
    }

    /** @param list<PublicProjectData> $projects */
    private function bindReaders(array $projects): void
    {
        $this->bindSupportingReaders();
        $this->app->instance(PublicProjectReader::class, new class($projects) implements PublicProjectReader
        {
            /** @param list<PublicProjectData> $projects */
            public function __construct(private readonly array $projects) {}

            public function all(string $locale): array
            {
                return $this->projects;
            }

            public function featured(string $locale): array
            {
                return $this->projects;
            }

            public function findBySlug(string $locale, string $slug): ?PublicProjectData
            {
                foreach ($this->projects as $project) {
                    if ($project->slug === $slug) {
                        return $project;
                    }
                }

                return null;
            }
        });
    }

    private function bindSupportingReaders(): void
    {
        $this->app->instance(PublicProfileReader::class, new class implements PublicProfileReader
        {
            public function forLocale(string $locale): ?PublicProfileData
            {
                return new PublicProfileData(
                    displayName: 'Alaa Khalil',
                    professionalTitles: ['Développeur PHP / Laravel', 'Pilotage technique'],
                    summary: 'Je conçois des applications web robustes et utiles.',
                    biography: 'Un parcours full-stack orienté produit, qualité et mise en production.',
                    location: 'France',
                    availability: 'Disponible pour échanger',
                );
            }
        });
        $this->app->instance(PublicSettingsReader::class, new class implements PublicSettingsReader
        {
            public function forLocale(string $locale): ?PublicSettingsData
            {
                return new PublicSettingsData(
                    siteName: 'Alaa Khalil',
                    locale: $locale,
                    email: 'contact@example.test',
                    phone: null,
                    socialLinks: ['github' => 'https://github.com/example'],
                    featureFlags: ['activity' => true],
                    contactFormEnabled: true,
                );
            }
        });
        $this->app->instance(PublicCareerReader::class, new class implements PublicCareerReader
        {
            public function forLocale(string $locale): ?PublicCareerData
            {
                return new PublicCareerData(
                    experiences: [[
                        'key' => 'cosika',
                        'organization' => 'COSIKA',
                        'role' => 'Développeur PHP / Laravel',
                        'employment_type' => 'Alternance',
                        'location' => 'France',
                        'summary' => 'Applications métier et API.',
                        'highlights' => ['Laravel', 'Vue.js', 'Qualité'],
                        'start' => ['year' => 2024, 'month' => 9],
                        'end' => null,
                        'is_current' => true,
                        'achievements' => [[
                            'key' => 'sql',
                            'statement' => 'Un cas mesuré est passé de 385 requêtes SQL à 6.',
                            'is_quantified' => true,
                        ]],
                    ]],
                    education: [[
                        'key' => 'school',
                        'institution' => 'MyDigitalSchool',
                        'program' => 'Manager de Projet Web et Digital',
                        'level' => 'RNCP 7',
                        'location' => 'Angers',
                        'summary' => null,
                        'start' => ['year' => 2024, 'month' => null],
                        'end' => ['year' => 2026, 'month' => null],
                    ]],
                    certifications: [],
                    languages: [],
                );
            }
        });
        $this->app->instance(PublicSkillsReader::class, new class implements PublicSkillsReader
        {
            public function forLocale(string $locale): ?PublicSkillsData
            {
                return new PublicSkillsData([[
                    'key' => 'backend',
                    'name' => 'Backend',
                    'skills' => [
                        ['key' => 'php', 'name' => 'PHP', 'description' => null],
                        ['key' => 'laravel', 'name' => 'Laravel', 'description' => null],
                    ],
                ]]);
            }
        });
    }

    private function projectData(string $slug, string $title): PublicProjectData
    {
        return new PublicProjectData(
            slug: $slug,
            title: $title,
            summary: 'Une réalisation publique vérifiée.',
            role: 'Développeur full-stack',
            lifecycleStatus: 'maintained',
            technologies: ['Laravel', 'PHP', 'PostgreSQL'],
            dates: [
                'start' => ['year' => 2025, 'month' => 1],
                'end' => ['year' => 2026, 'month' => 6],
                'ongoing' => false,
            ],
            featured: true,
            repositoryUrl: 'https://github.com/example/project',
            demoUrl: 'https://example.test',
            sections: [[
                'type' => 'context',
                'heading' => 'Contexte vérifié',
                'body' => 'Cette section est publiée depuis le CMS.',
            ]],
            media: [],
        );
    }

    /** @param list<string> $locales */
    private function storedProject(string $slug, string $status, array $locales): Project
    {
        $project = Project::factory()->create([
            'slug' => $slug,
            'publication_status' => $status,
            'published_at' => $status === 'published' ? now() : null,
            'is_featured' => true,
            'featured_order' => 10,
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

    private function pngContents(): string
    {
        $content = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVQI12P4//8/AAX+Av7czFnnAAAAAElFTkSuQmCC',
            true,
        );
        self::assertIsString($content);

        return $content;
    }
}
