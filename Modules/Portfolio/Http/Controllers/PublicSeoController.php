<?php

declare(strict_types=1);

namespace Modules\Portfolio\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\PreferredLocale;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Modules\Portfolio\Support\Hreflang;
use Modules\Profile\Contracts\PublicProfileReader;
use Modules\Projects\Contracts\PublicProjectReader;
use Modules\Projects\Data\PublicProjectData;

final class PublicSeoController extends Controller
{
    public function __construct(
        private readonly PublicProjectReader $projects,
        private readonly PublicProfileReader $profiles,
    ) {}

    public function sitemap(): Response
    {
        // Une lecture par langue : les langues d'un projet se déduisent des listes, sans findBySlug par projet.
        $projectsByLocale = [];
        $slugsByLocale = [];
        foreach (PreferredLocale::SUPPORTED as $locale) {
            $projectsByLocale[$locale] = $this->projects->all($locale);
            $slugsByLocale[$locale] = array_map(static fn (PublicProjectData $project): string => $project->slug, $projectsByLocale[$locale]);
        }

        $urls = [];
        foreach (PreferredLocale::SUPPORTED as $locale) {
            // <lastmod> = vraie date de modification : projets de la langue, et profil pour l'accueil.
            // Pages légales : pas de date fiable, donc pas de <lastmod> plutôt qu'une date inventée.
            $projectsUpdatedAt = self::latest(array_map(static fn (PublicProjectData $project): ?string => $project->updatedAt, $projectsByLocale[$locale]));
            $lastModified = [
                'portfolio.home' => self::latest([$projectsUpdatedAt, $this->profiles->forLocale($locale)?->updatedAt]),
                'portfolio.projects.index' => $projectsUpdatedAt,
                'portfolio.legal' => null,
                'portfolio.privacy' => null,
            ];
            foreach ($lastModified as $routeName => $updatedAt) {
                $urls[] = [
                    'location' => route($routeName, ['locale' => $locale]),
                    'lastmod' => $updatedAt,
                    'alternates' => Hreflang::forRoute($routeName),
                ];
            }

            foreach ($projectsByLocale[$locale] as $project) {
                $slug = $project->slug;
                $urls[] = [
                    'location' => route('portfolio.projects.show', ['locale' => $locale, 'slug' => $slug]),
                    'lastmod' => $project->updatedAt,
                    'alternates' => Hreflang::forRoute('portfolio.projects.show', ['slug' => $slug], array_keys(array_filter(
                        $slugsByLocale,
                        static fn (array $slugs): bool => in_array($slug, $slugs, true),
                    ))),
                ];
            }
        }

        return response(
            view('portfolio.seo.sitemap', ['urls' => $urls])->render(),
            200,
            ['Content-Type' => 'application/xml; charset=UTF-8', 'Cache-Control' => 'public, max-age=3600'],
        );
    }

    /**
     * Date ISO 8601 la plus récente (les dates ISO de même fuseau se comparent comme des chaînes).
     *
     * @param  list<string|null>  $dates
     */
    private static function latest(array $dates): ?string
    {
        $dates = array_filter($dates);

        return $dates === [] ? null : max($dates);
    }

    /**
     * Les moteurs IA ont chacun leur agent : une section par agent, qui reprend les mêmes règles
     * (un robot qui trouve sa section ignore celle de `*`).
     */
    private const AI_CRAWLERS = [
        'GPTBot', 'OAI-SearchBot', 'ChatGPT-User',
        'ClaudeBot', 'Claude-SearchBot', 'Claude-User',
        'PerplexityBot', 'Perplexity-User',
        'Google-Extended', 'Applebot-Extended', 'CCBot', 'Meta-ExternalAgent', 'MistralAI-User', 'DuckAssistBot',
    ];

    public function robots(): Response
    {
        $rules = ['Allow: /', 'Disallow: /dashboard', 'Disallow: /login', 'Disallow: /forgot-password', 'Disallow: /reset-password'];
        $lines = ['User-agent: *', ...$rules, ''];
        foreach (self::AI_CRAWLERS as $agent) {
            $lines[] = 'User-agent: '.$agent;
        }
        array_push($lines, ...$rules);
        $lines[] = '';
        $lines[] = 'Sitemap: '.route('portfolio.sitemap');
        $lines[] = '';

        return response(implode("\n", $lines), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    /** Résumé Markdown pour les assistants IA (convention llms.txt) : qui, quoi, et les pages à lire. */
    public function llms(): Response
    {
        $lines = [
            '# '.__('portfolio.meta.home_title', [], 'fr'),
            '',
            '> '.__('portfolio.meta.home_description', [], 'fr'),
            '> '.__('portfolio.meta.home_description', [], 'en'),
            '',
        ];
        foreach (['fr' => 'Français', 'en' => 'English'] as $locale => $language) {
            $lines[] = '## '.$language;
            $lines[] = '';
            $lines[] = '- ['.__('portfolio.meta.home_title', [], $locale).']('.route('portfolio.home', ['locale' => $locale]).')';
            $lines[] = '- ['.__('portfolio.nav.projects', [], $locale).']('.route('portfolio.projects.index', ['locale' => $locale]).')';
            foreach ($this->projects->all($locale) as $project) {
                $summary = Str::squish($project->summary);
                $stack = $project->technologies === [] ? '' : ' ('.implode(', ', $project->technologies).')';
                $lines[] = '- ['.$project->title.']('.route('portfolio.projects.show', ['locale' => $locale, 'slug' => $project->slug]).'): '.$summary.$stack;
            }
            $lines[] = '';
        }

        return response(implode("\n", $lines), 200, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
