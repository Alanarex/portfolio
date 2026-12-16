<!DOCTYPE html>
<html lang="{{ $locale }}" class="no-js">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $meta['title'] }}</title>
    <meta name="description" content="{{ $meta['description'] }}">
    <meta name="theme-color" content="#faf6f6" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#0b090a" media="(prefers-color-scheme: dark)">
    @php
        // Image de partage : visuel du projet si disponible, sinon l'image 1200×630 du site si elle est déployée,
        // sinon le portrait (vertical 640×800 → carte « summary »).
        $shareImage = $ogImage ?? (is_file(public_path('assets/brand/og-image-1200x630.jpg'))
            ? [
                'url' => asset('assets/brand/og-image-1200x630.jpg'),
                'width' => 1200,
                'height' => 630,
                'alt' => __('portfolio.meta.home_title'),
                'type' => 'image/jpeg',
            ]
            : [
                'url' => asset('assets/brand/portrait-hero-640.webp'),
                'width' => 640,
                'height' => 800,
                'alt' => __('portfolio.hero.portrait_alt'),
                'type' => 'image/webp',
            ]);
        $shareImageSized = $shareImage['width'] !== null && $shareImage['height'] !== null;
        $largeCard = $shareImageSized && $shareImage['width'] > $shareImage['height'];
    @endphp
    <meta name="robots" content="index, follow, max-image-preview:large, max-snippet:-1">
    <meta name="author" content="{{ $profile?->displayName ?? __('portfolio.brand_fallback') }}">
    <meta property="og:type" content="{{ $ogType ?? 'website' }}">
    @isset($modifiedTime)
    <meta property="article:modified_time" content="{{ $modifiedTime }}">
    @endisset
    <meta property="og:site_name" content="{{ $settings?->siteName ?? __('portfolio.brand_fallback') }}">
    <meta property="og:locale" content="{{ $locale === 'fr' ? 'fr_FR' : 'en_GB' }}">
    @if (isset($alternates[$alternateLocale]))
    <meta property="og:locale:alternate" content="{{ $locale === 'fr' ? 'en_GB' : 'fr_FR' }}">
    @endif
    <meta property="og:title" content="{{ $meta['title'] }}">
    <meta property="og:description" content="{{ $meta['description'] }}">
    <meta property="og:url" content="{{ $meta['canonical'] }}">
    <meta property="og:image" content="{{ $shareImage['url'] }}">
    @if ($shareImageSized)
    <meta property="og:image:width" content="{{ $shareImage['width'] }}">
    <meta property="og:image:height" content="{{ $shareImage['height'] }}">
    @endif
    @isset($shareImage['type'])
    <meta property="og:image:type" content="{{ $shareImage['type'] }}">
    @endisset
    <meta property="og:image:alt" content="{{ $shareImage['alt'] }}">
    <meta name="twitter:card" content="{{ $largeCard ? 'summary_large_image' : 'summary' }}">
    <meta name="twitter:title" content="{{ $meta['title'] }}">
    <meta name="twitter:description" content="{{ $meta['description'] }}">
    <meta name="twitter:image" content="{{ $shareImage['url'] }}">
    <meta name="twitter:image:alt" content="{{ $shareImage['alt'] }}">
    <link rel="alternate" type="text/markdown" title="llms.txt" href="{{ route('portfolio.llms') }}">
    {{-- Tab icon follows the browser/OS colour scheme; favicon.ico is the fallback. --}}
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    {{-- Google Search : icône sans media query, taille multiple de 48 px, dans le HTML initial. --}}
    <link rel="icon" type="image/png" sizes="48x48" href="{{ asset('favicons/favicon-48x48.png') }}">
    <link rel="icon" type="image/png" sizes="192x192" href="{{ asset('favicons/android-chrome-192x192.png') }}">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('favicons/light/favicon-32x32.png') }}" media="(prefers-color-scheme: light)">
    <link rel="icon" type="image/png" sizes="16x16" href="{{ asset('favicons/light/favicon-16x16.png') }}" media="(prefers-color-scheme: light)">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('favicons/dark/favicon-32x32.png') }}" media="(prefers-color-scheme: dark)">
    <link rel="icon" type="image/png" sizes="16x16" href="{{ asset('favicons/dark/favicon-16x16.png') }}" media="(prefers-color-scheme: dark)">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
    <link rel="manifest" href="{{ asset('site.webmanifest') }}">
    <link rel="canonical" href="{{ $meta['canonical'] }}">
    {{-- Carte Hreflang fournie par le contrôleur (x-default compris), identique à celle du sitemap. --}}
    @foreach ($alternates as $hreflang => $hreflangUrl)
    <link rel="alternate" hreflang="{{ $hreflang }}" href="{{ $hreflangUrl }}">
    @endforeach
    <script type="application/ld+json">{!! json_encode($structuredData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        (function () {
            var root = document.documentElement;
            root.classList.remove('no-js');
            root.classList.add('js');
            try {
                var theme = localStorage.getItem('portfolio-theme');
                if (theme !== 'dark' && theme !== 'light') {
                    theme = matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark';
                }
                root.setAttribute('data-theme', theme);
                // Robots (Googlebot, moteurs IA, Lighthouse) : pas de rideau de 3,9 s devant le contenu à analyser.
                var bot = navigator.webdriver || /bot|crawl|spider|slurp|lighthouse|headless|gptbot|claude|perplexity/i.test(navigator.userAgent);
                if (bot || sessionStorage.getItem('loaded') || matchMedia('(prefers-reduced-motion: reduce)').matches) {
                    root.classList.add('no-loader');
                }
                // Arrivée après un changement de langue : le rideau se retire pour révéler la page.
                var wipe = sessionStorage.getItem('portfolio-wipe');
                if (wipe) {
                    sessionStorage.removeItem('portfolio-wipe');
                    if (!matchMedia('(prefers-reduced-motion: reduce)').matches) {
                        root.classList.add('lang-entering');
                        root.setAttribute('data-wipe', wipe);
                    }
                }
            } catch (e) {
                root.classList.add('no-loader');
            }
        })();
    </script>
    {{-- Polices des titres (au-dessus de la ligne de flottaison) : fichiers versionnés lus dans le manifeste Vite. --}}
    @foreach (['400', '700'] as $fontWeight)
        @php
            $fontUrl = \Illuminate\Support\Facades\Vite::asset("node_modules/@fontsource/orbitron/files/orbitron-latin-{$fontWeight}-normal.woff2");
        @endphp
        @if ($fontUrl !== '')
    <link rel="preload" href="{{ $fontUrl }}" as="font" type="font/woff2" crossorigin>
        @endif
    @endforeach
    @vite(['resources/css/public.css', 'resources/js/public.ts'])
</head>
@php
    $brandName = $profile?->displayName ?? $settings?->siteName ?? __('portfolio.brand_fallback');
    $homeUrl = route('portfolio.home', ['locale' => $locale]);
    $socialLinks = $settings?->socialLinks ?? [];
    // « À propos » regroupe activité, formation et intérêts : visible dès qu'une de ces parties l'est.
    $navSections = collect(['projets' => 'projects', 'experience' => 'experience', 'competences' => 'skills', 'a-propos' => 'about', 'contact' => 'contact'])
        ->filter(fn (string $key, string $anchor): bool => $anchor === 'a-propos'
            ? collect(['activite', 'formation', 'interets'])->contains(fn (string $part): bool => $settings?->sectionVisible($part) ?? true)
            : ($settings?->sectionVisible($anchor) ?? true));
    $contactOn = $settings?->sectionVisible('contact') ?? true;
@endphp
<body class="public-portfolio" data-analytics-driver="null">
    <a href="#main-content" class="skip-link">{{ __('portfolio.skip') }}</a>
    <div class="lang-wipe" aria-hidden="true"><span></span></div>
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        (function () {
            var label = document.documentElement.getAttribute('data-wipe');
            if (label) {
                document.querySelector('.lang-wipe span').textContent = label;
            }
        })();
    </script>
    <div class="scroll-progress" aria-hidden="true"></div>

    @if (($page ?? 'home') === 'home')
        <div class="loader theme-dark" role="status" aria-label="{{ __('portfolio.loading') }}">
            <div class="loader__inner">
                @include('portfolio.partials.gauge', ['class' => 'gauge--loader'])
            </div>
        </div>
    @endif

    <header class="site-header">
        <div class="container site-header__inner">
            <a class="brand" href="{{ $homeUrl }}" aria-label="{{ $brandName }} — {{ __('portfolio.nav.home') }}">
                <img class="brand__logo logo-for-light" src="{{ asset('assets/brand/logo-light-96.webp') }}" width="36" height="36" alt="">
                <img class="brand__logo logo-for-dark" src="{{ asset('assets/brand/logo-dark-96.webp') }}" width="36" height="36" alt="">
                <span class="brand__name">{{ $brandName }}</span>
            </a>

            <nav class="site-nav" id="site-nav" aria-label="{{ __('portfolio.navigation') }}">
                @foreach ($navSections as $anchor => $key)
                    <a href="{{ $homeUrl }}#{{ $anchor }}">{{ __('portfolio.nav.'.$key) }}</a>
                @endforeach
            </nav>

            <div class="site-tools">
                <a class="lang-switch" href="{{ $alternateUrl }}" hreflang="{{ $alternateLocale }}" lang="{{ $alternateLocale }}" aria-label="{{ __('portfolio.language_switch') }}">
                    <span @if ($locale === 'fr') aria-current="true" @endif>FR</span><span @if ($locale === 'en') aria-current="true" @endif>EN</span>
                </a>
                <button class="theme-toggle" type="button" data-theme-toggle aria-label="{{ __('portfolio.theme.label') }}" data-label-dark="{{ __('portfolio.theme.to_dark') }}" data-label-light="{{ __('portfolio.theme.to_light') }}">
                    <svg class="theme-toggle__sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4.5" fill="currentColor"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1 7 17M17 7l2.1-2.1" stroke="currentColor" stroke-width="2" stroke-linecap="round" fill="none"/></svg>
                    <svg class="theme-toggle__moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20.5 14.2A8.5 8.5 0 0 1 9.8 3.5a8.5 8.5 0 1 0 10.7 10.7Z" fill="currentColor"/></svg>
                </button>
                @if ($contactOn)<a class="button button--small site-cta" href="{{ $homeUrl }}#contact"><span>{{ __('portfolio.hero.contact_cta') }}</span><span class="button__arrow" aria-hidden="true">→</span></a>@endif
                <button class="menu-toggle" type="button" data-menu-toggle aria-expanded="false" aria-controls="mobile-menu" aria-label="{{ __('portfolio.menu.open') }}" data-label-open="{{ __('portfolio.menu.open') }}" data-label-close="{{ __('portfolio.menu.close') }}">
                    <svg viewBox="0 0 20 20" aria-hidden="true"><path class="menu-toggle__bars" d="M3 6h14M3 14h14" stroke="currentColor" stroke-width="2" stroke-linecap="round" fill="none"/><path class="menu-toggle__cross" d="M4 4l12 12M16 4L4 16" stroke="currentColor" stroke-width="2" stroke-linecap="round" fill="none"/></svg>
                </button>
            </div>
        </div>
    </header>

    {{-- Feuille de menu mobile : réservée aux écrans étroits avec JavaScript (public/menu.ts) ; sans JS, la navigation reste dans l'en-tête. --}}
    <div class="menu-sheet" id="mobile-menu" role="dialog" aria-modal="true" aria-label="{{ __('portfolio.menu.label') }}" data-menu hidden>
        <nav class="menu-sheet__nav" aria-label="{{ __('portfolio.navigation') }}">
            @foreach ($navSections as $anchor => $key)
                <a href="{{ $homeUrl }}#{{ $anchor }}"><span><span class="menu-sheet__num" aria-hidden="true">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>{{ __('portfolio.nav.'.$key) }}</span><span aria-hidden="true">→</span></a>
            @endforeach
        </nav>
        <div class="menu-sheet__prefs" role="group" aria-label="{{ __('portfolio.menu.preferences') }}">
            <div class="menu-sheet__row">
                <span>{{ __('portfolio.theme.label') }}</span>
                <button class="theme-toggle theme-toggle--menu" type="button" data-theme-toggle-menu aria-label="{{ __('portfolio.theme.label') }}" data-label-dark="{{ __('portfolio.theme.to_dark') }}" data-label-light="{{ __('portfolio.theme.to_light') }}">
                    <svg class="theme-toggle__sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4.5" fill="currentColor"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1 7 17M17 7l2.1-2.1" stroke="currentColor" stroke-width="2" stroke-linecap="round" fill="none"/></svg>
                    <svg class="theme-toggle__moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20.5 14.2A8.5 8.5 0 0 1 9.8 3.5a8.5 8.5 0 1 0 10.7 10.7Z" fill="currentColor"/></svg>
                </button>
            </div>
            @if ($contactOn)<a class="button" href="{{ $homeUrl }}#contact"><span>{{ __('portfolio.hero.contact_cta') }}</span><span class="button__arrow" aria-hidden="true">→</span></a>@endif
        </div>
    </div>

    <main id="main-content" tabindex="-1">
        @yield('content')
    </main>

    <footer class="site-footer">
        <div class="container site-footer__inner">
            <p>© {{ date('Y') }} {{ $brandName }} · {{ __('portfolio.footer.rights') }}</p>
            <nav class="site-footer__links" aria-label="{{ __('portfolio.footer.label') }}">
                <a href="{{ $homeUrl }}">{{ __('portfolio.nav.home') }}</a>
                <a href="{{ route('portfolio.projects.index', ['locale' => $locale]) }}">{{ __('portfolio.nav.projects') }}</a>
                @foreach ($socialLinks as $platform => $url)
                    <a href="{{ $url }}" rel="noopener noreferrer" target="_blank">{{ __('portfolio.contact.platforms.'.$platform) }}</a>
                @endforeach
                <a href="{{ route('portfolio.privacy', ['locale' => $locale]) }}">{{ __('portfolio.footer.privacy') }}</a>
                <a href="{{ route('portfolio.legal', ['locale' => $locale]) }}">{{ __('portfolio.footer.legal') }}</a>
            </nav>
        </div>
    </footer>
</body>
</html>
