{{-- P-619: the SOLAR frame - the owner's new theme for the whole site, switched on for the home page alone.

     The head is the storefront's own, word for word: the title, the canonical, the alternates, the share card,
     the icon and the ONE stylesheet (ADR 0033). Nothing about a redesign changes what a crawler is told, and
     copying that part would have made two places to keep in step.

     What is different is the BODY: the kit's utility strip, logo, search, contacts, account and navigation
     instead of P-613's header, and the kit's footer instead of ours. The bottom bar (P-589) stays - it is
     behaviour, not decoration, and the design says nothing about it.

     Variables: as the app layout, plus $solarLinks (the routes the kit names) and $cartCount. --}}
{{-- P-304: the storefront frame. Variables: $title, $description (optional), $canonical and
     $alternates (both optional: the 404 page has neither), $noindex (optional: true for a plain `noindex`, or the exact directive, e.g. `noindex,follow`), $switch
     (language => absolute address of this same page). --}}
{{-- P-350: the description is trimmed at its edges once, here, because both tags that print it (the meta description and the og:/twitter: ones) are made below from this one variable. --}}
@php
    $description = isset($description) ? \App\Modules\Sites\Seo\PageMeta::trimEdges($description) : null;
    // P-626: the theme's named routes belong to the FRAME, not to each page that wears it. A controller may
    // still hand them over (the home and the category work them out anyway), and a page that simply extends
    // this layout no longer has to remember - the header and the footer are never left without them.
    $solarLinks = $solarLinks ?? \App\Modules\Sites\Support\SolarLinks::of(app()->getLocale());
    // P-630: the v3 chrome names them `$v3Links`; the same addresses under the name its partials use.
    $v3Links = $v3Links ?? $solarLinks;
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
    <link rel="preload" href="/fonts/manrope-cyrillic-400-normal.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="/fonts/manrope-cyrillic-800-normal.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="/css/storefront.css?v={{ filemtime(public_path('css/storefront.css')) }}">
    @stack('head')
</head>
{{-- P-620: a page of the theme may add a word of its own to the wrapper (the category is `.sn.ct`) and may
     put a block BESIDE the content - its side catalogue. A page that does neither, like the home, is laid
     out exactly as it was. --}}
{{-- P-630: the CHROME of this frame is v3's, the same one the home wears (P-629) - the header, the footer,
     the face, the width and the landscape. The BODY of each page is its own and is not touched: the side
     catalogue with its short names (P-620), the server's calculator (P-624), the cart with its deposit
     (P-626..P-628) and the price tables stand as they were, under the classes they were written with.

     `solar` is therefore on a WRAPPER around the header and the footer, and not on the body. That is not
     tidiness: the kit's stylesheet begins with a reset - `a`, `button`, `:focus-visible`, `img`, and a
     `.deposit` of its own - and on the body it reached the pages themselves. Measured, in one browser run:
     the three-line deposit of a row became seven lines, the three chips of a row broke onto two, the focus
     ring went back to the kit's 3 px where P-473 allows one of 2, a disabled button lost its own dimming
     and the breadcrumbs lost their colour. Around the chrome alone it reaches the chrome alone. --}}
<body class="sn @yield('theme')">
    <a class="sn-skip" href="#main">{{ __('sites.solar.skip') }}</a>
    {{-- P-630 (the owner's measurement of 06.11): the chrome stands OUTSIDE the content's container. Nested
         inside it, the header and the footer of v3 drew their own `.container` within an already padded box
         and came out at 1136 px against the 1280 of the content beside them and of the home - 144 px
         narrower than the page they frame. They carry their own width; they need no box around them. --}}
    <div class="solar v3-chrome">@include('sites.prokat.partials.v3.header')</div>
    <div class="sn-container">
        @hasSection('aside')
            <div class="ct-layout">
                @yield('aside')
                <main id="main">
                    @yield('content')
                </main>
            </div>
        @else
            <main id="main">
                @yield('content')
            </main>
        @endif
        {{-- P-620 (the owner's review of 04.11, finding 4): a page with a side catalogue may put its lower
             blocks BESIDE the grid rather than inside it - the full width of the container, as the footer
             has. The editorial and SEO texts of a category are long, and in the narrow column of products
             they became a ribbon the reader scrolls twice as far. The kit keeps them inside `main`; this is
             a departure from it, and the owner's own. A page that yields nothing here is laid out as
             before. --}}
        @hasSection('wide')
            <div class="ct-wide">@yield('wide')</div>
        @endif
    </div>
    <div class="solar v3-chrome">@include('sites.prokat.partials.v3.footer')</div>
    {{-- P-589: the sticky bar of the lists and the cart, under everything and over the page, on every
         storefront page - this one included. It is behaviour, and the design of the home page says nothing
         about it; `body { padding-bottom }` above already keeps it off the footer. --}}
    @include('sites.prokat.partials.bottom-bar')
    {{-- P-630: the script of the CHROME belongs to the chrome, not to a page. The navigation of v3 is served
         open (ADR 0033) and folded on a phone only when this file puts `solar-js` on - so a page that wore
         the chrome without it kept the menu open over its own content, which is what the browser run caught
         on the category and the product. It binds the date finder too, where there is one. --}}
    <script src="/js/v3-nav.js?v={{ filemtime(public_path('js/v3-nav.js')) }}" defer></script>
    {{-- P-629: the click-to-open rule of every date field of the storefront, in one delegated listener
         (P-340 had it inside the calculator's own form, so the finder and the cart went without). --}}
    <script src="/js/date-input.js?v={{ filemtime(public_path('js/date-input.js')) }}" defer></script>
    {{-- P-620: the script is the PAGE's, not the frame's. The home's solar-nav.js expects its date form, and
         the category drives its own menu (the kit's README says the same) - loading both would put two
         listeners on one button. Each page names the one it needs. --}}
    @yield('scripts')
</body>
</html>
