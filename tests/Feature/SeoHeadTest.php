<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\File;
use Illuminate\Support\HtmlString;
use Tests\TestCase;

/** <head> public : image de partage par défaut et préchargement des polices de titre. */
final class SeoHeadTest extends TestCase
{
    use RefreshDatabase;

    public function test_share_image_falls_back_to_the_portrait_and_a_summary_card_without_the_og_image(): void
    {
        $this->app->usePublicPath($this->publicDirectory(withOgImage: false));

        $this->get('/fr')
            ->assertOk()
            ->assertSee('<meta property="og:image" content="'.asset('assets/brand/portrait-hero-640.webp').'">', false)
            ->assertSee('<meta property="og:image:type" content="image/webp">', false)
            ->assertSee('<meta name="twitter:card" content="summary">', false);
    }

    public function test_share_image_uses_the_1200x630_og_image_when_it_is_deployed(): void
    {
        $this->app->usePublicPath($this->publicDirectory(withOgImage: true));

        $this->get('/en')
            ->assertOk()
            ->assertSee('<meta property="og:image" content="'.asset('assets/brand/og-image-1200x630.jpg').'">', false)
            ->assertSee('<meta property="og:image:width" content="1200">', false)
            ->assertSee('<meta property="og:image:height" content="630">', false)
            ->assertSee('<meta property="og:image:type" content="image/jpeg">', false)
            ->assertSee('<meta name="twitter:card" content="summary_large_image">', false);
    }

    public function test_title_fonts_are_preloaded_from_the_vite_manifest(): void
    {
        $this->swap(Vite::class, new class extends Vite
        {
            public function __invoke($entrypoints, $buildDirectory = null): HtmlString
            {
                return new HtmlString('');
            }

            public function asset($asset, $buildDirectory = null): string
            {
                return '/build/assets/'.basename($asset);
            }
        });

        $this->get('/fr')
            ->assertOk()
            ->assertSee('<link rel="preload" href="/build/assets/orbitron-latin-400-normal.woff2" as="font" type="font/woff2" crossorigin>', false)
            ->assertSee('<link rel="preload" href="/build/assets/orbitron-latin-700-normal.woff2" as="font" type="font/woff2" crossorigin>', false);
    }

    public function test_no_font_preload_is_emitted_when_vite_has_no_asset(): void
    {
        $this->withoutVite();

        $this->get('/fr')->assertOk()->assertDontSee('as="font"', false);
    }

    private function publicDirectory(bool $withOgImage): string
    {
        $directory = sys_get_temp_dir().'/portfolio-public-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($directory.'/assets/brand');
        if ($withOgImage) {
            File::put($directory.'/assets/brand/og-image-1200x630.jpg', 'jpeg');
        }
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($directory));

        return $directory;
    }
}
