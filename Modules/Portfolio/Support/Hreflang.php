<?php

declare(strict_types=1);

namespace Modules\Portfolio\Support;

use App\Support\PreferredLocale;

/**
 * Carte hreflang d'une page (langue → URL, plus x-default), partagée par le <head> des pages et le sitemap :
 * Google exige que les deux déclarent exactement les mêmes versions.
 */
final class Hreflang
{
    /**
     * @param  array<string, string>  $parameters  paramètres de route hors locale
     * @param  list<string>|null  $locales  langues où la page existe (toutes par défaut)
     * @return array<string, string>
     */
    public static function forRoute(string $routeName, array $parameters = [], ?array $locales = null): array
    {
        $alternates = [];
        foreach (PreferredLocale::SUPPORTED as $locale) {
            if ($locales === null || in_array($locale, $locales, true)) {
                $alternates[$locale] = route($routeName, ['locale' => $locale, ...$parameters]);
            }
        }

        $default = $alternates[PreferredLocale::DEFAULT] ?? reset($alternates);
        if ($default !== false) {
            $alternates['x-default'] = $default;
        }

        return $alternates;
    }
}
