{{-- P-305, then P-620: a category page, in the owner's SOLAR design (docs/design/category-kit).

     The second page of the redesign. The theme - the header, the navigation, the footer - is P-619's and is
     REUSED: the kit ships its own copy of solar.css and we do not take it, which is what its README says to
     do when the theme is already in the project. What this page adds is its own `.ct` block: the side
     catalogue beside the content, the breadcrumbs, the intro, the price table, the advice and the FAQ.

     Variables: $jsonLd (P-315), $name, $metaTitle, $metaDescription (P-314), $products, $subcategories,
     $description (html or null), $pageLinks, $priceTable (P-307, first page only, or null), $filter (P-460)
     and $narrowedToNothing, $seo (P-335: `before`, `below-list`, `after`, `catalogTitle`), $crumbs.

     The filter and the rows of products keep the markup they have until P-621 and P-622 dress them; this
     card is the FRAME they are put into.

     Nothing here may touch the park's stock or bookings (ADR 0010). --}}
@extends('sites.prokat.layouts.solar', ['title' => $metaTitle, 'description' => $metaDescription])

@include('sites.prokat.partials.json-ld', ['blocks' => $jsonLd])

@section('theme', 'ct')

@section('aside')
    {{-- P-451: the menu is told where the visitor stands, so it opens that branch. --}}
    @php($menu = \App\Modules\Sites\Support\StorefrontMenu::for(app()->getLocale(), (string) request()->route('slug')))
    @include('sites.prokat.partials.solar.catalogue', ['withBlog' => false])
@endsection

@section('content')
    @include('sites.prokat.partials.trail', ['crumbs' => $crumbs])
    <h1>{{ $name }}</h1>

    {{-- P-335: the category's OWN words, as the theme wrote them - the full text, not an excerpt. The three
         cards beside them are the design's, and their words are the theme's own (they say nothing about a
         particular category, so they are one text in lang/ and not nine). --}}
    <section class="ct-intro">
        @foreach ($seo['before'] as $block)
            @include('sites.prokat.partials.category-seo', ['block' => $block])
        @endforeach

        {{-- P-620 (the owner's review of 04.11, finding 3): the intro stood TWICE on the pages that have
             words of their own. The block above is the category's (P-335) and it already carries the three
             facts and the two actions - in ITS own words («Обрати намет», not «Обрати спорядження») - so
             the theme's generic copy below it said the same thing a second time, a line lower.

             It is kept, and not deleted, because most categories have no text of their own: there the
             theme's three cards are the only intro there is. One block on every page - the page's own
             where it exists, the theme's where it does not. --}}
        {{-- P-644 (the owner, 08.11): the three cards and the two buttons used to stand HERE, above the
             list. He moved them under it - see `@section('wide')` below - so that a visitor meets the goods
             first and the words after them. What stays above is what names the page: the heading and the
             chips of the sub-sections. --}}

        {{-- P-620 (the owner's review of 04.11, finding 2): the children of a section are shown ONCE, as the
             design's chips. Until this round the page printed them twice - these chips and, below the intro,
             a grid of big buttons with the categories' photographs. The note that stood here said the page
             «keeps both»; the owner read it and decided otherwise, so the grid is gone.

             What goes with it is named, because it cannot be read off the page any more: the photographs of
             the child categories (`category-images:import` brings them, and nothing else on the storefront
             shows them), and the two browser guards that measured that grid's rows - P-469 (every cell of a
             row the same height) and P-481 (a row as tall as ITS tallest cell, not the grid's). Both are
             retired with this card rather than pointed at something else: there is no second page with such
             a grid. The heading the CMS writes above the children (P-335) stays, and titles the chips. --}}
        @if ($subcategories !== [])
            @if ($seo['catalogTitle'] !== null)
                <h2 class="seo-landing-catalog-title">{{ $seo['catalogTitle'] }}</h2>
            @endif
            <nav class="ct-chips" aria-label="{{ __('sites.solar.subcategories') }}">
                @foreach ($subcategories as $sub)
                    <a href="{{ $sub['url'] }}">{{ $sub['name'] }}</a>
                @endforeach
            </nav>
        @endif
    </section>

    @if ($filter !== null)
        @include('sites.prokat.partials.category-filter', ['filter' => $filter])
    @endif

    <section id="products">
        @if ($products !== [])
            <div id="product-list" class="product-rows">
                <ul class="products">
                    @foreach ($products as $product)
                        @include('sites.prokat.partials.product-row', ['product' => $product])
                    @endforeach
                </ul>
            </div>

            @include('sites.prokat.partials.pagination', ['links' => $pageLinks])
        @elseif ($narrowedToNothing)
            <p class="ct-empty filter-none">{{ __('sites.filter.none') }} <a href="{{ $filter['action'] }}">{{ __('sites.filter.reset_all') }}</a>.</p>
        @elseif ($subcategories === [])
            <p class="ct-empty">{{ __('sites.category.empty') }}</p>
        @endif
    </section>

@endsection

{{-- P-620 (the owner's review of 04.11, finding 4): everything below the list of products stands at the
     FULL width of the container, out of the narrow column the side catalogue leaves. Those blocks are text
     and tables - the category's own words, the price table, the advice, the FAQ - and none of them belongs
     to the list beside the catalogue. The order on the page is unchanged; only the width is. --}}
@section('wide')
    {{-- P-644: the blocks the owner moved down, in the order he asked for - his cards and buttons first,
         the blog after them, and only then everything that was already here (the words of the section, the
         prices, the advice, the questions). --}}
    @if ($seo['before'] === [])
        <div class="ct-info-grid">
            <div><h3>{{ __('sites.solar.fit') }}</h3><p>{{ __('sites.solar.fit_text') }}</p></div>
            <div><h3>{{ __('sites.solar.conditions') }}</h3><p>{{ __('sites.solar.conditions_text') }}</p></div>
            <div><h3>{{ __('sites.solar.booking') }}</h3><p>{{ __('sites.solar.booking_text') }}</p></div>
        </div>

        <div class="ct-intro-actions">
            <a class="sn-button" href="#products">{{ __('sites.solar.choose') }}</a>
            @isset($solarLinks['rules'])
                <a class="sn-button sn-outline" href="{{ $solarLinks['rules'] }}">{{ __('sites.solar.rules') }}</a>
            @endisset
        </div>
    @endif

    @include('sites.prokat.partials.solar.blog-block', ['menu' => $menu])

    @foreach ($seo['below-list'] as $block)
        @include('sites.prokat.partials.category-seo', ['block' => $block])
    @endforeach

    @if ($description !== null)
        <section class="ct-section ct-editorial">
            <div class="category-description">{!! $description !!}</div>
        </section>
    @endif

    {{-- P-307: our own table of tariffs, and it keeps its OWN fold.

         The kit unfolds it with a button and a script. Ours folds by markup alone - a checkbox and its
         label - and `RentalPriceTableTest` holds that nothing scripted touches the table: «it reads in full
         without JavaScript». That is stricter than the kit's button and older than this card, so the button
         is not taken. The look of the table is the storefront's own here, inside the theme's section. --}}
    @if ($priceTable !== null)
        <section class="ct-prices ct-section">
            @include('sites.prokat.partials.price-table', ['table' => $priceTable])
        </section>
    @endif

    {{-- The advice is the theme's own words - it says nothing about a particular category - and the
         telephone beside it is the shop's (P-421). --}}
    <section class="ct-section">
        <h2>{{ __('sites.solar.how_to_choose') }}</h2>
        <div class="ct-advice-grid">
            <article><h3>{{ __('sites.solar.advice_1') }}</h3><p>{{ __('sites.solar.advice_1_text') }}</p></article>
            <article><h3>{{ __('sites.solar.advice_2') }}</h3><p>{{ __('sites.solar.advice_2_text') }}</p></article>
            <article><h3>{{ __('sites.solar.advice_3') }}</h3><p>{{ __('sites.solar.advice_3_text') }}</p></article>
        </div>
        <aside class="ct-team-advice">
            <div><h3>{{ __('sites.solar.team') }}</h3><p>{{ __('sites.solar.team_text') }}</p></div>
            {{-- The telephone is NOT repeated here. It stands in the header of every page (P-421), and the
                 categories that have a support block of their own print it there too (P-335); a third copy
                 on one screen says nothing new and is what `CategorySeoBlocksTest` counts. --}}
            <div><span>{{ __('sites.solar.need_advice') }}</span>@isset($solarLinks['contacts'])<a href="{{ $solarLinks['contacts'] }}">{{ __('sites.solar.contacts') }}</a>@endisset</div>
        </aside>
        <nav class="ct-related" aria-label="{{ __('sites.solar.useful_links') }}">
            @isset($solarLinks['delivery'])<a href="{{ $solarLinks['delivery'] }}">{{ __('sites.solar.delivery') }}</a>@endisset
            @isset($solarLinks['rules'])<a href="{{ $solarLinks['rules'] }}">{{ __('sites.solar.rules') }}</a>@endisset
            @isset($solarLinks['sale'])<a href="{{ $solarLinks['sale'] }}">{{ __('sites.solar.sale') }}</a>@endisset
            <a href="{{ $solarLinks['catalog'] }}">{{ __('sites.solar.whole_catalogue') }}</a>
        </nav>
    </section>

    {{-- The FAQ of the shop, which is the one we have: it is about the rental and not about a category, and
         it is the same source the home page and the structured data read. A FAQ per category is a card of
         its own, and inventing nine would be inventing content. --}}
    @if ($faq !== null)
        <section class="ct-section">
            <h2>{{ $faq['title'] }}</h2>
            @foreach ($faq['items'] as [$question, $answer])
                <details class="sn-faq">
                    <summary>{{ $question }}<span aria-hidden="true">+</span></summary>
                    <p>{!! str_replace(':faq', $faq['link'], $answer) !!}</p>
                </details>
            @endforeach
        </section>
    @endif

    @foreach ($seo['after'] as $block)
        @include('sites.prokat.partials.category-seo', ['block' => $block])
    @endforeach

@endsection

@section('scripts')
    <script src="/js/category-nav.js?v={{ filemtime(public_path('js/category-nav.js')) }}" defer></script>
@endsection
