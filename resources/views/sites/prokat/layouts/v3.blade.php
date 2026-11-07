{{-- P-629: the frame of SOLAR v3 - the owner's audited redesign (docs/design/solar-v3-kit), and from his
     decision of 05.11 the BASE look of this theme. The home page wears it first; P-630 carries it to the
     category, the product and the cart.

     The head is the storefront's own, word for word, as it was in the v1 frame (P-619): the title, the
     canonical, the alternates, the share card, the icons and the ONE stylesheet (ADR 0033). The kit ships a
     `partials/seo.blade.php` of its own and it is deliberately NOT taken - it would be a second place that
     writes a title and a canonical, and ours is the one the SEO guards and the production snapshot already
     hold. What the kit's example DID add and we had not got is below: the robots line and the Organization /
     WebSite graph, which the controller passes.

     The body wears `solar`, the class every selector of the kit begins with. The bottom bar of P-589 stays
     and the kit's own `mobile-dock` is NOT taken: ours carries the live counters of the four lists and the
     cart, and two docks on one screen is two docks (the same call as `.ct-dock` in P-620).

     Variables: as the app layout, plus $v3Links (SolarLinks) and the page's own content. --}}
@php
    $description = isset($description) ? \App\Modules\Sites\Seo\PageMeta::trimEdges($description) : null;
    $v3Links = $v3Links ?? $solarLinks ?? \App\Modules\Sites\Support\SolarLinks::of(app()->getLocale());
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#faf4ec">
    <title>{{ $title }}</title>
    @isset($description)
        <meta name="description" content="{{ $description }}">
    @endisset
    {{-- P-629: the robots line the v3 kit asks for, and NOT its environment switch. The kit writes
         `noindex` off production so that its own demo is not indexed; ours would then say one thing in a
         test and another on the live site, and `SnapshotParityTest` compares what this page renders with
         what production answers. A page that must not be indexed says so through `$noindex`, as every
         other page of this storefront does. --}}
    <meta name="robots" content="{{ empty($noindex) ? 'index, follow' : (is_string($noindex) ? $noindex : 'noindex') }}">
    @isset($canonical)
        <link rel="canonical" href="{{ $canonical }}">
    @endisset
    @if (!empty($alternates))
        @foreach ($alternates as $hreflang => $href)
            <link rel="alternate" hreflang="{{ $hreflang }}" href="{{ $href }}">
        @endforeach
    @endif
    @foreach (\App\Modules\Sites\Support\SocialCard::tags($socialKind ?? null, $title, $description ?? null, $canonical ?? null, $alternates ?? null, $socialImage ?? null, $socialProduct ?? null) as [$attribute, $key, $value])
        <meta {{ $attribute }}="{{ $key }}" content="{{ $value }}">
    @endforeach
    <link rel="icon" href="/images/logo.svg?v={{ filemtime(public_path('images/logo.svg')) }}" type="image/svg+xml">
    <link rel="icon" href="/favicon.ico?v={{ filemtime(public_path('favicon.ico')) }}" sizes="16x16">
    {{-- The face the page is set in, asked for before the stylesheet names it: the two weights the first
         screen uses. `font-display: swap` is in the @font-face itself, so the words are readable while they
         load. --}}
    <link rel="preload" href="/fonts/manrope-cyrillic-400-normal.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="/fonts/manrope-cyrillic-800-normal.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="/css/storefront.css?v={{ filemtime(public_path('css/storefront.css')) }}">
    @stack('head')
</head>
<body class="solar">
    <a class="skip" href="#main">{{ __('sites.solar.skip') }}</a>
    @include('sites.prokat.partials.v3.header')
    <main id="main" class="container">
        @yield('content')
    </main>
    @include('sites.prokat.partials.v3.footer')
    {{-- P-589: the sticky bar of the lists and the cart, as on every other page of this storefront. --}}
    @include('sites.prokat.partials.bottom-bar')
    {{-- P-630: the script of the CHROME belongs to the chrome, not to a page - a page that wore the chrome
         without it kept the menu open over its own content, which is what the browser run caught on the
         category and the product. P-633 round five removed that menu and its fold; what the script still
         binds is the pointer behaviour of the row of sections, and the date finder where there is one. --}}
    <script src="/js/v3-nav.js?v={{ filemtime(public_path('js/v3-nav.js')) }}" defer></script>
    {{-- P-629: the click-to-open rule of every date field of the storefront, in one delegated listener
         (P-340 had it inside the calculator's own form, so the finder and the cart went without). --}}
    <script src="/js/date-input.js?v={{ filemtime(public_path('js/date-input.js')) }}" defer></script>
    @yield('scripts')
</body>
</html>
