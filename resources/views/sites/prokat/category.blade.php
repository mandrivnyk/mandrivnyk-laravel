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
    @include('sites.prokat.partials.solar.catalogue')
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

        {{-- P-620: the design's chips - a short way to a child category from the intro itself. They do NOT
             replace the section grid below: that grid carries the categories' own PHOTOS and its rows are
             measured by P-469/P-481/P-491, so the page keeps both - the chips to jump, the grid to browse. --}}
        @if ($subcategories !== [])
            <nav class="ct-chips" aria-label="{{ __('sites.solar.subcategories') }}">
                @foreach ($subcategories as $sub)
                    <a href="{{ $sub['url'] }}">{{ $sub['name'] }}</a>
                @endforeach
            </nav>
        @endif
    </section>

    @if ($subcategories !== [])
        @if ($seo['catalogTitle'] !== null)
            <h2 class="seo-landing-catalog-title">{{ $seo['catalogTitle'] }}</h2>
        @endif
        <ul class="subcategories">
            @foreach ($subcategories as $sub)
                <li>
                    <a href="{{ $sub['url'] }}">
                        @if ($sub['image'])
                            <x-catalogue.picture :image="$sub['image']" :alt="$sub['name']" />
                        @endif
                        <span>{{ $sub['name'] }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    @endif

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
