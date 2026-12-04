{{-- P-306: a product page. Variables: $jsonLd (P-315, App\Modules\Sites\Seo\CatalogueJsonLd: the page's structured-data blocks), $name, $metaTitle and $metaDescription (P-314, App\Modules\Sites\Seo\PageMeta), $images (CatalogueImage, in data order), $prices
     (P-338, CardPrices::of: deposit and used, whole hryvnias, each null when absent; the daily rates live only in the $tariff table), $offers and $firstOffer (P-507, SaleOffers::of: every variant of the product with its state, name, price and whether it can be bought, used first - and the id checked by default, or null when nothing can), $attributes
     (type, rows), $tags (P-344: each name and url - the url is null for a tag with no page in this language), $tariff (tiers, next, after, or null), $cartAddUrl and $cartProduct (P-341: where the calculator's dates go into the cart, and the product's slug), $buyUrl (P-507: the ONE address the one purchase button posts a variant's id to), $calculatorUrl and $closedDates (P-340: where the calculator asks, and the shop's closed dates, the same on every page), $guide (P-339, ProductGuide::for: url, title, ukrainianOnly), $related (P-339: cross and up, each a list of listing cards), $summary (P-334: plain text or null) and $description (html or null, own language only). A block with nothing to show is
     not printed. Nothing here may touch the park's stock or bookings (ADR 0010). --}}
@extends('sites.prokat.layouts.solar', ['title' => $metaTitle, 'description' => $metaDescription])

@include('sites.prokat.partials.json-ld', ['blocks' => $jsonLd])

{{-- P-623: the product wears the SOLAR theme, over the `ct` frame of the category (the column beside the
     page is the same object) plus its own `pd` block. --}}
@section('theme', 'ct pd')

@section('aside')
    {{-- P-451: the menu is told which branch the visitor stands in - here the product's own category. --}}
    {{-- The BLOCK form on purpose: Blade pulls `@php … @endphp` out of the file FIRST, with one
         non-greedy match, so a one-line `@php(…)` standing above a later `@php … @endphp` block pairs
         with THAT block's `@endphp` and swallows everything between them. This page has such a block in
         the gallery; the category page has none, which is why the same line works there. --}}
    @php
        $menu = \App\Modules\Sites\Support\StorefrontMenu::for(app()->getLocale(), (string) $categorySlug);
    @endphp
    @include('sites.prokat.partials.solar.catalogue')
@endsection

@section('content')
    @include('sites.prokat.partials.trail', ['crumbs' => $crumbs])
    {{-- P-590: `data-product` is legacy's own hook (`data-product=ID`), and it is on the heading because the
         heading is the product: /js/guest-lists.js reads it to write «Переглянуті», and the toggles of P-591/592
         will read the same one. It is an id of a published product, which the page already prints everywhere. --}}
    <h1 data-product="{{ $productId }}">{{ $name }}</h1>

    {{-- P-623: the two columns of the owner's design - the photographs on one side, and on the other
         everything a visitor DECIDES with: the price of a thing that is sold, the calculator, the lists,
         and what can be bought. On a phone they stack in that order, which is the order P-450 measured:
         nothing of the page's prose stands between the pictures and the price. --}}
    <div class="pd-top">
        <div class="pd-media">
        {{-- P-446: one big photo and the rest as thumbnails. Every photo is a link to its large file, so without the script a
             click still opens it; /js/gallery.js (plain, no library) swaps the clicked thumbnail into the big place, and a click on the
             big photo opens it in a lightbox. The markup stays one <picture> per photo (the first is the big one, is-active). --}}
        @if ($images->isNotEmpty())
            @php
                $derivatives = app(\App\Modules\Rental\Images\ImageDerivativeService::class);
                $disk = \Illuminate\Support\Facades\Storage::disk('public');
                $sizesMain = '(min-width: 640px) 640px, 100vw';
                $sizesThumb = '72px';
            @endphp
            <ul class="gallery{{ $images->count() === 1 ? ' gallery-single' : '' }}" data-gallery data-sizes-main="{{ $sizesMain }}" data-sizes-thumb="{{ $sizesThumb }}" data-close="{{ __('sites.product.gallery_close') }}" data-prev="{{ __('sites.product.gallery_prev') }}" data-next="{{ __('sites.product.gallery_next') }}">
                @foreach ($images as $image)
                    @php
                        // P-446: the link goes to the ORIGINAL file (catalogue_images.path), the one the derivatives are cut from: on the real data no
                        // derivative is wider than 400 px, so "the widest derivative" would open a picture smaller than the one on the page.
                        // An original that is not on the disk falls back to the widest derivative.
                        if ($disk->exists($image->path)) {
                            $large = $disk->url($image->path);
                        } else {
                            $widths = $derivatives->applicableWidths($image->width);
                            $large = $widths === [] ? $disk->url($image->path) : $disk->url($derivatives->derivativePath($image->path, max($widths), 'jpeg'));
                        }
                    @endphp
                    <li{!! $loop->first ? ' class="is-active"' : '' !!}>
                        <a href="{{ $large }}"><x-catalogue.picture :image="$image" :alt="$name" :eager="$loop->first" :sizes="$loop->first ? $sizesMain : $sizesThumb" /></a>
                    </li>
                @endforeach
            </ul>
            <script src="/js/gallery.js?v={{ filemtime(public_path('js/gallery.js')) }}" defer></script>
        @endif
        {{-- P-623 (the owner's review of 07.11): the product's own words stand UNDER the photographs and
             ABOVE «Ціна прокату», in this same left column - photo, text, price. They used to stand below
             both columns, which is where P-450 had put them to keep the price on the first screen of a
             phone; the owner has looked at the page again and asked for this order instead.

             It cost that first screen NOTHING, which is worth writing down because the opposite was
             expected: prose above the rate table should push it down. Measured on 07.11 at 375 px, the
             first rate is read at 1123 px against 1142 before, and on a single-photo product at 1033
             against 1052 - because the tags went from here to the foot of the page in the same move.
             `ProductCardTest` holds both numbers. --}}
        @if ($summary !== null)
            <p class="product-summary">{{ $summary }}</p>
        @endif
        </div>
        {{-- P-623 (the owner's review of 06.11): the rate table is the LOWER LEFT of the four blocks the
             owner laid out - under the gallery, beside «Що купити» and below the calculator. It keeps the
             square grid of all fourteen tariffs; the owner cancelled the full-width horizontal version on
             the same day. In the SOURCE it stands right after the photographs, and that is deliberate: a
             phone has one column, the order of the file is the order of the screen, and P-450 asks for the
             rate to be read as high as the theme allows. On a wide screen `grid-template-areas` puts it in
             the second row, so what the file says and what the eye sees are both right.

             Three things of the kit are NOT taken here.
             It is a `<details>` that folds - ours does not, and the heading inside is an `<h2>` the outline
             guard counts (`sites:snapshot:content`), so a `<summary>` saying the same words would either
             duplicate that heading or remove it. Its grid of 14 tiles is not taken either: the TABLE is ours
             (P-307/P-508), and its cells are the very cells a category row prints as chips - `ProductRowsTest`
             compares the two by their computed border, radius and ground, so restyling one restyles both. --}}
        @if ($tariff !== null)
            <div class="pd-card pd-rates">
                <section class="tariff">
                    <h2>{{ __('sites.product.tariff') }}</h2>
                    {{-- P-446: has-next lets the stylesheet make the last row (the rate of every next day) a full-width line; the rows themselves stay plain. --}}
                    <table>
                        <tbody{!! $tariff['next'] !== null ? ' class="has-next"' : '' !!}>
                            @foreach ($tariff['tiers'] as $tier)
                                <tr>
                                    <th scope="row">{{ trans_choice('sites.product.days', $tier['day'], ['count' => $tier['day']]) }}</th>
                                    <td>{{ number_format($tier['price'], 0, '', ' ') }} {{ __('sites.category.currency') }}</td>
                                </tr>
                            @endforeach
                            @if ($tariff['next'] !== null)
                                <tr>
                                    <th scope="row">{{ __('sites.product.next_day') }}</th>
                                    <td>{{ number_format($tariff['next'], 0, '', ' ') }} {{ __('sites.category.currency') }}</td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </section>
            </div>
        @endif

        {{-- P-623 (the owner, 06.11): the UPPER RIGHT block - the calculator, its top level with the top
             of the gallery beside it. The price of a thing that is SOLD stays above it, where P-508 and
             `OneListOfWhatIsForSaleTest` ask for it («the price stays above»): it is one line, and it is
             the answer to «what does it cost» that comes before «what do my dates cost». --}}
        <div class="pd-offer" id="rental">
        {{-- P-338: the same numbers and words as a card in a listing (partials/product-card), minus the four daily
             rates: the tariff table below is their one place. "Used" is the used variant's own price, not
             price() (ADR 0023: that falls back to the first new variant, which the label would misname). --}}
        {{-- P-450: the ORDER below is the point. Between the photos and the rental price stands only the PRICE of a thing that is
             sold (P-478), nothing else: the deposit, the short text and the tags used to stand there (57 + 82 + 112 px at 375 px,
             measured on the owner's own product), and with 28 photos the price was 1075 px down.
             P-507 (owner, 26.10) moved the buying itself DOWN, under the calculator: production keeps the purchase button on the
             first screen (theme supreme, product.html + product.cart.html) and P-447 followed it, but a list of nine variants is
             not a button and would push the rental price off the screen again. So the first screen keeps the price, and the choice
             of what to buy stands under the calculator, where there is room for it. Nothing is dropped - only lower. --}}
        @include('sites.prokat.partials.sale-price', ['prices' => $prices])

        @if ($tariff !== null)
            {{-- P-340: prices a rental for the visitor's dates; asks nothing about the park (ADR 0010). --}}
            @include('sites.prokat.partials.calculator', ['url' => $calculatorUrl, 'closedDates' => $closedDates, 'cartAddUrl' => $cartAddUrl, 'cartProduct' => $cartProduct, 'hasUsedPrice' => $prices['used'] !== null, 'depositSum' => $prices['deposit'], 'variantChoices' => $variantChoices, 'productUrl' => $productUrl, 'calculated' => $calculated])
        @else
            {{-- P-508: the deposit is printed ONCE, and its place is the calculator's plate. A product with no tariff has no
                 calculator, so the plate has nowhere to stand and the line stands on its own - as it did before this card.
                 Never both: that was the defect P-508 found (the same sentence twice on one screen). --}}
            <x-storefront.deposit :sum="$prices['deposit']" />
        @endif
        </div>

        {{-- P-623 (the owner, 06.11): «Що купити» - the LOWER RIGHT block, under the calculator and level
             with the rate table beside it. Everything the visitor buys with in one place: the two lists,
             the used and new pieces, how many, and the one button. Nothing here changed but WHERE it
             stands: the offers come ready from SaleOffers and the server decides (P-625). --}}
        <div class="pd-buy">
        {{-- P-591/592: the two guest lists a visitor can put this product on, from the one component.

             Under the buying block, which is where legacy puts them too: `div.p_buttons` stands right after
             `product.cart.html` in `wa-data/public/shop/themes/supreme/product.html` (read 02.11), not under the title.
             P-599 moved them here on the owner's decision of 02.11: under the title the row cost 63 px (the title ended
             at 301, the gallery began at 364) and pushed the bottom of the price to 826 px on a 375x812 phone, past the
             812 of P-450 - the one thing the first screen is for. --}}
        <p class="product-lists">
            <x-storefront.list-toggle list="favourites" :product="$productId" :active="$inFavourites" />
            <x-storefront.list-toggle list="compare" :product="$productId" :active="$inComparison" />
        </p>

        {{-- P-507 (owner, 26.10): ONE list of what can be bought - used pieces and new variants together, under the
             calculator, with ONE button. Used pieces are here, available or not; a NEW variant only where NewForSale
             offers it (P-570); the list comes ready from SaleOffers, so nothing is decided here.
             `disabled` is a hint to the browser - the guard is CartController::buy, and since P-570 only a used row can
             carry it: every new row printed can be bought. A row with no price is a used piece with none in the catalogue
             (a new one always has a price - NewForSale::isOffered demands it). No availability, no counts (ADR 0010). --}}
        @if ($offers !== [])
            <form class="sale-offers" method="post" action="{{ $buyUrl }}" data-sale-offers>
                <fieldset class="sale-offers__choice">
                    <legend>{{ __('sites.product.buy_choice') }}</legend>
                    @foreach ($offers as $offer)
                        <label class="sale-offers__option{{ $offer['state'] === 'used' ? ' is-used' : '' }}{{ $offer['available'] ? '' : ' is-off' }}">
                            <input type="radio" name="variant" value="{{ $offer['id'] }}" required @disabled(! $offer['available']) @checked($offer['id'] === $firstOffer)>
                            <span class="sale-offers__mark">{{ __('sites.product.state_'.$offer['state']) }}</span>
                            <span class="sale-offers__name">{{ $offer['name'] ?? __('sites.product.variant') }}</span>
                            @if ($offer['price'] !== null)
                                <span class="sale-offers__price">{{ number_format($offer['price'], 0, '', ' ') }} {{ __('sites.category.currency') }}</span>
                            @endif
                            @unless ($offer['available'])
                                <span class="sale-offers__off">{{ __('sites.product.not_for_sale') }}</span>
                            @endunless
                        </label>
                    @endforeach
                </fieldset>
                {{-- P-625: HOW MANY. A used piece is one thing and says so; a new one may be taken up to what
                     is left in stock - and the field carries NO `max`, because the stock is a gate and never a
                     figure on a page (`BuyNewTest`: «the stock is a gate, not a figure for a page»). What
                     binds is the SERVER: `CartController::buy` reads the stock of the CHOSEN variant again
                     and clamps to it, which is also the only ceiling that can follow a radio without a
                     script. Printed where a new row can be bought at all; a page of used pieces alone keeps
                     the one-press purchase it had, because there is one of each of them. --}}
                @php($canBuyNew = collect($offers)->contains(fn (array $offer) => $offer['state'] === 'new' && $offer['available']))
                @if ($canBuyNew)
                    <label class="sale-offers__quantity">{{ __('sites.cart.quantity') }}
                        <input type="number" name="quantity" min="1" step="1" value="1" inputmode="numeric">
                    </label>
                    <p class="sale-offers__unique">{{ __('sites.product.used_is_one') }}</p>
                @endif
                {{-- A button that always refuses is worse than no button: when nothing can be bought, the list stands alone. --}}
                @if ($firstOffer !== null)
                    <button type="submit" class="btn">{{ __('sites.cart.buy') }}</button>
                @endif
            </form>
        @endif
        </div>
    </div>


    {{-- P-459 (the owner's return of 25.10): the three tabs of production's product page - Огляд, Характеристики,
         Відгуки. Radio buttons and CSS, no library and no script (ADR 0033): the tabs work with JavaScript off,
         and the content of ALL THREE is in the markup, so a search engine loses nothing (that is why it is not
         loaded on demand). With CSS off every panel simply shows, one under another.

         What is in «Огляд», and why: the short text and the description (what this thing IS) plus the four
         explanations of HOW renting works - payment by days, pickup, Nova Poshta, the FAQ. Those four stand in
         production right under the buying block, and they answer the questions a person asks before deciding;
         the specifications are a reference, so they get a tab of their own, whole and uncut. --}}
    {{-- P-655 (the owner, 04.12): «Комплектація» is a tab of its own, and it is here only when this product
         HAS one. The radio, the label and the panel appear together or not at all - a tab that opens on an
         empty panel is worse than no tab, and most products have nothing to put in it. «Огляд» stays the one
         that is open at first whatever happens. --}}
    <section class="tabs" id="product-tabs" aria-label="{{ __('sites.product.tabs') }}">
        <input class="tabs__radio" type="radio" name="product-tab" id="tab-overview" checked>
        @if ($kit !== null)
            <input class="tabs__radio" type="radio" name="product-tab" id="tab-kit">
        @endif
        <input class="tabs__radio" type="radio" name="product-tab" id="tab-specs">
        <input class="tabs__radio" type="radio" name="product-tab" id="tab-reviews">
        <div class="tabs__strip">
            <label class="tabs__tab" for="tab-overview">{{ __('sites.product.tab_overview') }}</label>
            @if ($kit !== null)
                <label class="tabs__tab" for="tab-kit">{{ __('sites.product.tab_kit') }}</label>
            @endif
            <label class="tabs__tab" for="tab-specs">{{ __('sites.product.tab_specs') }}</label>
            {{-- The count is zero and says so: the legacy has no reviews at all (P-445), and the FORM is not this
                 card's work - it is moderation and spam, named as separate work. --}}
            <label class="tabs__tab" for="tab-reviews">{{ __('sites.product.tab_reviews', ['count' => 0]) }}</label>
        </div>

        <div class="tabs__panel tabs__panel--overview">
            @if ($description !== null)
                <div class="product-description">{!! $description !!}</div>
            @endif
            {{-- P-459: the four explanations production prints under the buying block. The words are quoted from our
                 own approved copy (the landing kits and the delivery words of P-390), not written here. --}}
            <ul class="product-why">
                <li><strong>{{ __('sites.product.why_pay') }}</strong> {{ __('sites.product.why_pay_text') }}</li>
                <li><strong>{{ __('sites.product.why_pickup') }}</strong> {{ __('category_seo.pickup_address') }}</li>
                <li><strong>{{ __('sites.product.why_post') }}</strong> {{ __('sites.product.why_post_text') }}</li>
                <li><strong>{{ __('sites.product.why_faq') }}</strong> <a href="{{ \App\Modules\Sites\Support\StorefrontUrl::path(app()->getLocale(), (string) config('sites.landings.links.'.app()->getLocale().'.faq')) }}">{{ __('sites.product.why_faq_link') }}</a></li>
            </ul>
        </div>

        @if ($kit !== null)
            <div class="tabs__panel tabs__panel--kit">
                <p class="product-kit">{{ $kit }}</p>
            </div>
        @endif

        <div class="tabs__panel tabs__panel--specs">
            @if ($attributes['rows'] !== [])
                @if ($attributes['type'] !== null)
                    <p class="product-type">{{ __('sites.product.type') }}: {{ $attributes['type'] }}</p>
                @endif
                {{-- P-519: the ONE place of the characteristics, and the WHOLE list at once - the block of seven rows above the tabs is gone. --}}
                @include('sites.prokat.partials.attribute-rows', ['rows' => $attributes['rows']])
            @elseif ($attributes['type'] !== null)
                <p class="product-type">{{ __('sites.product.type') }}: {{ $attributes['type'] }}</p>
            @else
                <p class="hint">{{ __('sites.product.attributes_none') }}</p>
            @endif
        </div>

        <div class="tabs__panel tabs__panel--reviews">
            <p class="hint">{{ __('sites.product.reviews_none') }}</p>
        </div>
    </section>

    {{-- P-339: production's seo-product-guide.html: one link to an article, picked per category (ProductGuide). --}}
    <aside class="seo-context-links seo-product-guide" aria-labelledby="seo-product-guide-title">
        <h2 id="seo-product-guide-title">{{ __('sites.product.guide') }}</h2>
        @if ($guide['ukrainianOnly'] && app()->getLocale() !== 'uk')
            <p class="hint">{{ __('sites.product.guide_ukrainian') }}</p>
        @endif
        <a href="{{ $guide['url'] }}">{{ $guide['title'] }}</a>
    </aside>

    {{-- P-623 (the owner, 07.11): the tags belong at the FOOT of the page, under the guide, and not above
         the tabs where they stood. They are a way further into the catalogue, not a thing to read about
         this product, and a reader meets them after everything this page had to say. --}}
    @if ($tags !== [])
        <p class="tags">{{ __('sites.product.tags') }}: @foreach ($tags as $tag)@if ($tag['url'] !== null)<a href="{{ $tag['url'] }}">{{ $tag['name'] }}</a>@else{{ $tag['name'] }}@endif{{ $loop->last ? '' : ', ' }}@endforeach</p>
    @endif

    {{-- P-339: the products tied by hand, as production's two sliders; a list that is empty is not printed. --}}
    @foreach (['cross' => 'also_bought', 'up' => 'see_also'] as $kind => $heading)
        @if ($related[$kind] !== [])
            <section class="related {{ $kind === 'cross' ? 'related-cross' : 'related-up' }}">
                <h2>{{ __('sites.product.'.$heading) }}</h2>
                <ul class="products">
                    @foreach ($related[$kind] as $product)
                        @include('sites.prokat.partials.product-card', ['product' => $product])
                    @endforeach
                </ul>
            </section>
        @endif
    @endforeach
    {{-- P-623: on a phone the calculator is a screen away from the photographs, so the design keeps one
         button in sight that goes to it. It is a LINK to the block, not a second way to rent: pressing it
         scrolls, and the deciding is still done in the calculator itself. Only where there is one. --}}
    @if ($tariff !== null)
        <div class="pd-mobile-bar">
            <a class="sn-button" href="#rental">{{ __('sites.solar.choose_dates') }}</a>
        </div>
    @endif
@endsection

{{-- P-623: the menu and the first folded state of the column beside the page - the same script the category
     page uses, because it is the same frame. The product adds nothing to it; its own two scripts are the
     gallery's (printed beside the gallery) and cart-add.js below. --}}
@section('scripts')
    <script src="/js/category-nav.js?v={{ filemtime(public_path('js/category-nav.js')) }}" defer></script>
@endsection

{{-- P-593: one script for BOTH ways in - renting (data-cart-add, inside the calculator) and buying
     (data-sale-offers, below it). It lives on the PAGE and not in the calculator partial, because a product with
     something to buy and no tariff has no calculator at all, and the buy button must behave the same there.
     Pushed last so the head keeps its order: the calculator's own script, then this one. --}}
@push('head')
    <script src="/js/cart-add.js?v={{ filemtime(public_path('js/cart-add.js')) }}" defer></script>
@endpush
