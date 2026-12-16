<?php

declare(strict_types=1);

namespace Modules\Portfolio\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;
use Modules\Projects\Contracts\PublicProjectReader;

final class PublicSeoController extends Controller
{
    public function __construct(private readonly PublicProjectReader $projects) {}

    public function sitemap(): Response
    {
        $urls = [];
        foreach (['fr', 'en'] as $locale) {
            $urls[] = [
                'location' => route('portfolio.home', ['locale' => $locale]),
                'alternates' => $this->alternates('portfolio.home'),
            ];
            $urls[] = [
                'location' => route('portfolio.projects.index', ['locale' => $locale]),
                'alternates' => $this->alternates('portfolio.projects.index'),
            ];

            $urls[] = [
                'location' => route('portfolio.legal', ['locale' => $locale]),
                'alternates' => $this->alternates('portfolio.legal'),
            ];

            $urls[] = [
                'location' => route('portfolio.privacy', ['locale' => $locale]),
                'alternates' => $this->alternates('portfolio.privacy'),
            ];

            foreach ($this->projects->all($locale) as $project) {
                $urls[] = [
                    'location' => route('portfolio.projects.show', ['locale' => $locale, 'slug' => $project->slug]),
                    'alternates' => $this->projectAlternates($project->slug),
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
                $summary = trim(preg_replace('/\s+/', ' ', $project->summary) ?? '');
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

    /** @return array<string, string> */
    private function alternates(string $routeName): array
    {
        // Français = x-default, comme le hreflang des pages.
        return [
            'fr' => route($routeName, ['locale' => 'fr']),
            'en' => route($routeName, ['locale' => 'en']),
            'x-default' => route($routeName, ['locale' => 'fr']),
        ];
    }

    /** @return array<string, string> */
    private function projectAlternates(string $slug): array
    {
        $alternates = [];
        foreach (['fr', 'en'] as $locale) {
            if ($this->projects->findBySlug($locale, $slug) !== null) {
                $alternates[$locale] = route('portfolio.projects.show', compact('locale', 'slug'));
            }
        }
        $default = $alternates['fr'] ?? reset($alternates);
        if ($default !== false) {
            $alternates['x-default'] = $default;
        }

        return $alternates;
    }
}
