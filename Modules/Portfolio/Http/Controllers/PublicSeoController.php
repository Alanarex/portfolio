<?php

declare(strict_types=1);

namespace Modules\Portfolio\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;
use Modules\Projects\Contracts\PublicProjectReader;
use Modules\Projects\Data\PublicProjectData;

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
            $projects = $this->projects->all($locale);
            $urls[] = [
                'location' => route('portfolio.projects.index', ['locale' => $locale]),
                'alternates' => $this->alternates('portfolio.projects.index'),
                'lastModified' => $this->latest(array_map(static fn (PublicProjectData $project): ?string => $project->updatedAt, $projects)),
            ];

            $urls[] = [
                'location' => route('portfolio.legal', ['locale' => $locale]),
                'alternates' => $this->alternates('portfolio.legal'),
            ];

            $urls[] = [
                'location' => route('portfolio.privacy', ['locale' => $locale]),
                'alternates' => $this->alternates('portfolio.privacy'),
            ];

            foreach ($projects as $project) {
                $urls[] = [
                    'location' => route('portfolio.projects.show', ['locale' => $locale, 'slug' => $project->slug]),
                    'alternates' => $this->projectAlternates($project->slug),
                    'lastModified' => $project->updatedAt,
                ];
            }
        }

        return response(
            view('portfolio.seo.sitemap', ['urls' => $urls])->render(),
            200,
            ['Content-Type' => 'application/xml; charset=UTF-8'],
        );
    }

    public function robots(): Response
    {
        return response(implode("\n", [
            'User-agent: *',
            'Allow: /',
            'Disallow: /dashboard',
            'Disallow: /login',
            'Sitemap: '.route('portfolio.sitemap'),
            '',
        ]), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /**
     * Annotations hreflang d'une page traduite, avec x-default sur la version française (comme dans le <head>).
     *
     * @return array<string, string>
     */
    private function alternates(string $routeName): array
    {
        $fr = route($routeName, ['locale' => 'fr']);

        return ['fr' => $fr, 'en' => route($routeName, ['locale' => 'en']), 'x-default' => $fr];
    }

    /**
     * Étude de cas : paire FR/EN si elle est publiée dans les deux langues ; sinon, seule la version existante est
     * déclarée (avec x-default), comme dans le <head> : aucun hreflang ne pointe vers la liste de l'autre langue.
     *
     * @return array<string, string>
     */
    private function projectAlternates(string $slug): array
    {
        $alternates = [];
        foreach (['fr', 'en'] as $locale) {
            if ($this->projects->findBySlug($locale, $slug) !== null) {
                $alternates[$locale] = route('portfolio.projects.show', compact('locale', 'slug'));
            }
        }

        return $alternates === [] ? [] : [...$alternates, 'x-default' => $alternates['fr'] ?? $alternates['en']];
    }

    /** @param  list<string|null>  $dates  Dates ISO 8601 */
    private function latest(array $dates): ?string
    {
        $dates = array_values(array_filter($dates, static fn (?string $date): bool => $date !== null));
        if ($dates === []) {
            return null;
        }

        usort($dates, static fn (string $a, string $b): int => strtotime($b) <=> strtotime($a));

        return $dates[0];
    }
}
