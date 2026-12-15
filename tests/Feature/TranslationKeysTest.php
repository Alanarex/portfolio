<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

final class TranslationKeysTest extends TestCase
{
    public function test_every_literal_translation_key_in_blade_views_exists_in_each_locale(): void
    {
        $groups = array_map(
            static fn (string $path): string => pathinfo($path, PATHINFO_FILENAME),
            File::glob(lang_path('fr/*.php')),
        );
        $pattern = '/(?:__|trans|@lang)\(\s*[\'"]((?:'.implode('|', array_map('preg_quote', $groups)).')\.[\w.]*\w)[\'"]\s*[,)]/';

        $views = array_merge(
            File::allFiles(resource_path('views')),
            File::glob(base_path('Modules/*/Resources/views/**/*.blade.php')) ?: [],
        );

        $keys = [];
        foreach ($views as $view) {
            $path = (string) $view;
            if (! str_ends_with($path, '.blade.php')) {
                continue;
            }
            preg_match_all($pattern, (string) file_get_contents($path), $matches);
            foreach ($matches[1] as $key) {
                $keys[$key][] = str_replace(base_path().'/', '', $path);
            }
        }

        self::assertNotEmpty($keys, 'No translation keys were found: the scan is broken.');

        $missing = [];
        foreach (array_keys($keys) as $key) {
            foreach (['fr', 'en'] as $locale) {
                if (! Lang::hasForLocale($key, $locale)) {
                    $missing[] = "{$locale}: {$key} (".implode(', ', array_unique($keys[$key])).')';
                }
            }
        }

        self::assertSame([], $missing);
    }
}
