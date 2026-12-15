<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Vite;

/**
 * Polices critiques des pages publiques à précharger (<link rel="preload">), lues dans le manifeste Vite.
 *
 * Orbitron latin 400 (texte courant) et 700 (marque, titres) sont visibles dès le premier écran : les précharger évite
 * que le navigateur ne les découvre qu'après avoir analysé la feuille de style. La clé du manifeste dépend de
 * l'emplacement de node_modules : on cherche donc par nom de fichier. Sans manifeste (serveur Vite, tests), aucune.
 */
final class FontPreloads
{
    private const array FILES = [
        'orbitron-latin-400-normal.woff2',
        'orbitron-latin-700-normal.woff2',
    ];

    /** @var list<string>|null */
    private static ?array $resolved = null;

    /** @return list<string> */
    public static function urls(): array
    {
        if (Vite::isRunningHot()) {
            return [];
        }

        return self::$resolved ??= self::resolve();
    }

    /** @return list<string> */
    private static function resolve(): array
    {
        $path = public_path('build/manifest.json');
        if (! is_file($path)) {
            return [];
        }

        $manifest = json_decode((string) file_get_contents($path), true);
        if (! is_array($manifest)) {
            return [];
        }

        $urls = [];
        foreach (self::FILES as $file) {
            foreach ($manifest as $key => $chunk) {
                if (is_string($key) && str_ends_with($key, '/'.$file) && is_array($chunk) && is_string($chunk['file'] ?? null)) {
                    $urls[] = asset('build/'.$chunk['file']);
                    break;
                }
            }
        }

        return $urls;
    }

    /** Tests : oublie le manifeste lu. */
    public static function flush(): void
    {
        self::$resolved = null;
    }
}
