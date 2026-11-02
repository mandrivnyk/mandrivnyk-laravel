{{-- P-304: the storefront frame. Variables: $title, $description (optional), $canonical and
     $alternates (both optional: the 404 page has neither), $noindex (optional: true for a plain `noindex`, or the exact directive, e.g. `noindex,follow`), $switch
     (language => absolute address of this same page). --}}
{{-- P-350: the description is trimmed at its edges once, here, because both tags that print it (the meta description and the og:/twitter: ones) are made below from this one variable. --}}
@php
    $description = isset($description) ? \App\Modules\Sites\Seo\PageMeta::trimEdges($description) : null;
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    @isset($description)
        <meta name="description" content="{{ $description }}">
    @endisset
    @if (!empty($noindex))
        <meta name="robots" content="{{ is_string($noindex) ? $noindex : 'noindex' }}">
    @endif
    @isset($canonical)
        <link rel="canonical" href="{{ $canonical }}">
    @endisset
    @if (!empty($alternates))
        @foreach ($alternates as $hreflang => $href)
            <link rel="alternate" hreflang="{{ $hreflang }}" href="{{ $href }}">
        @endforeach
    @endif
    {{-- P-337: the share card. Optional variables: $socialKind (home, category, product), $socialImage (absolute address), $socialProduct (product only: title, price, video). Tags, sources and the product-page departure: SocialCard. --}}
    @foreach (\App\Modules\Sites\Support\SocialCard::tags($socialKind ?? null, $title, $description ?? null, $canonical ?? null, $alternates ?? null, $socialImage ?? null, $socialProduct ?? null) as [$attribute, $key, $value])
        <meta {{ $attribute }}="{{ $key }}" content="{{ $value }}">
    @endforeach
    {{-- P-452: the icon is named, not left to the browser's guess at /favicon.ico; the version is the file's time, so the old empty one is not kept.
         Owner 24.10: the icon is OUR vector (P-349), so it is not blurred on a dense screen; the 16x16 raster stays after it for whoever cannot read an SVG icon. --}}
    <link rel="icon" href="/images/logo.svg?v={{ filemtime(public_path('images/logo.svg')) }}" type="image/svg+xml">
    <link rel="icon" href="/favicon.ico?v={{ filemtime(public_path('favicon.ico')) }}" sizes="16x16">
    <link rel="stylesheet" href="/css/storefront.css?v={{ filemtime(public_path('css/storefront.css')) }}">
    @stack('head')
</head>
<body>
    {{-- P-583: the strip of information pages, above the header, as on the live site. --}}
    @include('sites.prokat.partials.info-strip')
    @include('sites.prokat.partials.header')
    {{-- P-451: the way round the shop - the bar under the header, the catalogue and the blog beside the content, on every page. --}}
    {{-- P-451: the menu is told where the visitor stands (the slug of a category page, null elsewhere) so it can open that branch. --}}
    @php($menu = \App\Modules\Sites\Support\StorefrontMenu::for(app()->getLocale(), str_ends_with((string) request()->route()?->getName(), '.category') ? (string) request()->route('slug') : null))
    @include('sites.prokat.partials.catalogue-bar')
    <div class="frame">
        <main>
            @yield('content')
        </main>
        @include('sites.prokat.partials.side')
    </div>
    @include('sites.prokat.partials.footer')
    {{-- P-589: the sticky bar of the lists and the cart, under everything and over the page, on every storefront
         page. Last in the markup on purpose: the keyboard reaches the content and the footer first, and a reader
         without the stylesheet gets it as the four links it is. --}}
    @include('sites.prokat.partials.bottom-bar')
</body>
</html>
