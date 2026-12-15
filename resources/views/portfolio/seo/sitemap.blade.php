{!! '<'.'?xml version="1.0" encoding="UTF-8"?'.'>' !!}
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">
@foreach ($urls as $url)
    <url>
        <loc>{{ $url['location'] }}</loc>
@if (($url['lastModified'] ?? null) !== null)
        <lastmod>{{ $url['lastModified'] }}</lastmod>
@endif
@foreach ($url['alternates'] as $locale => $alternate)
        <xhtml:link rel="alternate" hreflang="{{ $locale }}" href="{{ $alternate }}" />
@endforeach
    </url>
@endforeach
</urlset>
