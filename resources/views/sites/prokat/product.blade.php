{{-- P-306: a product page. Variables: $jsonLd (P-315, App\Modules\Sites\Seo\CatalogueJsonLd: the page's structured-data blocks), $name, $metaTitle and $metaDescription (P-314, App\Modules\Sites\Seo\PageMeta), $images (CatalogueImage, in data order), $prices
     (P-338, CardPrices::of: deposit and used, whole hryvnias, each null when absent; the daily rates live only in the $tariff table), $variants (state, name, article, price), $attributes
     (type, rows), $tags (P-344: each name and url - the url is null for a tag with no page in this language), $tariff (tiers, next, after, or null), $cartAddUrl and $cartProduct (P-341: where the calculator's dates go into the cart, and the product's slug), $canBuyUsed and $buyUrl (P-447: the used piece can be bought, and where the button posts), $calculatorUrl and $closedDates (P-340: where the calculator asks, and the shop's closed dates, the same on every page), $guide (P-339, ProductGuide::for: url, title, ukrainianOnly), $related (P-339: cross and up, each a list of listing cards), $summary (P-334: plain text or null) and $description (html or null, own language only). A block with nothing to show is
     not printed. Nothing here may touch the park's stock or bookings (ADR 0010). --}}
@extends('sites.prokat.layouts.app', ['title' => $metaTitle, 'description' => $metaDescription])

@include('sites.prokat.partials.json-ld', ['blocks' => $jsonLd])

@section('content')
    @include('sites.prokat.partials.trail', ['crumbs' => $crumbs])
    <h1>{{ $name }}</h1>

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

    {{-- P-338: the same numbers and words as a card in a listing (partials/product-card), minus the four daily
         rates: the tariff table below is their one place. "Used" is the used variant's own price, not
         price() (ADR 0023: that falls back to the first new variant, which the label would misname). --}}
    {{-- P-450: the ORDER below is the point. Between the photos and the rental price stands only the used price with its button, side by
         side in one row (P-447 wants the button on the first screen). The deposit, the short text and the tags used to stand there
         (57 + 82 + 112 px at 375 px, measured on the owner's own product), and with 28 photos the price was 1075 px down. Production
         (prokat.mandrivnyk.kiev.ua, theme supreme, product.html + product.cart.html) has the same shape: the purchase price and button,
         then the calculator with the deposit INSIDE it, and the tags last of all, under the whole column, the description in a tab below.
         Nothing is dropped: every block is still on the page, only lower. --}}
    @include('sites.prokat.partials.sale-price', ['prices' => $prices])
    @if ($prices['used'] !== null)
        <div class="used-offer">
        <p class="used">{{ __('sites.card.used') }}: {{ number_format($prices['used'], 0, '', ' ') }} {{ __('sites.category.currency') }}</p>
        {{-- P-447: the sentence above is now also an act. A plain form, no token (this page has no session); the cart takes the product and picks the used piece. --}}
        @if ($canBuyUsed)
            <form class="buy-used" method="post" action="{{ $buyUrl }}" data-buy-used>
                <input type="hidden" name="product" value="{{ $cartProduct }}">
                <button type="submit" class="btn">{{ __('sites.cart.buy_used') }}</button>
            </form>
        @endif
        </div>
    @endif

    {{-- P-483: buy NEW. Shown only when a new variant is in stock and its price is sane (NewForSale::offersOf); the number of units is never printed.
         A plain form that works without a script: one variant is a price and a button, several are a choice (radio) with each one's own price. --}}
    @if ($newOffers !== [])
        <form class="buy-new" method="post" action="{{ $buyNewUrl }}" data-buy-new>
            @if (count($newOffers) === 1)
                <p class="buy-new__price">{{ __('sites.cart.new_mark') }}: {{ number_format($newOffers[0]['price'], 0, '', ' ') }} {{ __('sites.category.currency') }}@if ($newOffers[0]['name'] !== null) ({{ $newOffers[0]['name'] }})@endif</p>
                <input type="hidden" name="variant" value="{{ $newOffers[0]['id'] }}">
            @else
                <fieldset class="buy-new__choice">
                    <legend>{{ __('sites.cart.new_variant') }}</legend>
                    @foreach ($newOffers as $offer)
                        <label class="buy-new__option">
                            <input type="radio" name="variant" value="{{ $offer['id'] }}" required{{ $loop->first ? ' checked' : '' }}>
                            <span>{{ $offer['name'] ?? __('sites.cart.new_mark') }}: {{ number_format($offer['price'], 0, '', ' ') }} {{ __('sites.category.currency') }}</span>
                        </label>
                    @endforeach
                </fieldset>
            @endif
            <button type="submit" class="btn">{{ __('sites.cart.buy_new') }}</button>
        </form>
    @endif

    @if ($tariff !== null)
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
    @endif

    {{-- P-459: the short text stands right after the price table, as it stands right under the title in production (nothing may go between
         the title and the price: P-450 keeps the price on the first 812 px screen). It used to come after the calculator, at 1541 px. --}}
    @if ($summary !== null)
        <p class="product-summary">{{ $summary }}</p>
    @endif

    {{-- P-450: the deposit follows the tariff it belongs to (it printed above it before). --}}
    {{-- P-464: production's line, the sum and then "OR document + the share" for each document of the settings. --}}
    @if ($depositLine !== null)
        <p class="deposit">{{ __('sites.calculator.deposit') }}: {{ number_format($depositLine['total'], 0, '', ' ') }} {{ __('sites.category.currency') }}@foreach ($depositLine['documents'] as $document) {{ __('sites.calculator.or') }} {{ $document }} + {{ number_format($depositLine['part'], 0, '', ' ') }} {{ __('sites.category.currency') }}@endforeach</p>
    @endif

    @if ($tariff !== null)
        {{-- P-340: prices a rental for the visitor's dates; asks nothing about the park (ADR 0010). --}}
        @include('sites.prokat.partials.calculator', ['url' => $calculatorUrl, 'closedDates' => $closedDates, 'cartAddUrl' => $cartAddUrl, 'cartProduct' => $cartProduct, 'hasUsedPrice' => $prices['used'] !== null, 'depositDocuments' => $depositLine['documents'] ?? []])
    @endif

    @if ($tags !== [])
        <p class="tags">{{ __('sites.product.tags') }}: @foreach ($tags as $tag)@if ($tag['url'] !== null)<a href="{{ $tag['url'] }}">{{ $tag['name'] }}</a>@else{{ $tag['name'] }}@endif{{ $loop->last ? '' : ', ' }}@endforeach</p>
    @endif

    {{-- P-446: the description follows the price and the calculator, not the other way round: a long text no longer pushes the price off the screen. --}}
    @if ($description !== null)
        <div class="product-description">{!! $description !!}</div>
    @endif

    @if ($variants !== [])
        <section class="variants">
            <h2>{{ __('sites.product.variants') }}</h2>
            <table>
                <thead>
                    <tr>
                        <th>{{ __('sites.product.state') }}</th>
                        <th>{{ __('sites.product.variant') }}</th>
                        <th>{{ __('sites.product.article') }}</th>
                        {{-- P-338, a deliberate name: the column holds each variant's own price, whatever the variant is
                             (new or used), so it says "Price". It used to share the key sites.category.price ("Purchase") with
                             the top line, which mislabelled the used price; now a key of its own. --}}
                        <th>{{ __('sites.product.variant_price') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($variants as $variant)
                        <tr>
                            <td>{{ __('sites.product.state_'.$variant['state']) }}</td>
                            <td>{{ $variant['name'] ?? '—' }}</td>
                            <td>{{ $variant['article'] ?? '—' }}</td>
                            <td>{{ $variant['price'] === null ? '—' : number_format($variant['price'], 0, '', ' ').' '.__('sites.category.currency') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    @if ($attributes['rows'] !== [])
        <section class="attributes">
            <h2>{{ __('sites.product.attributes') }}</h2>
            @if ($attributes['type'] !== null)
                <p class="product-type">{{ __('sites.product.type') }}: {{ $attributes['type'] }}</p>
            @endif
            @php
                // P-459: seven rows on the first pass (production's number); the rest behind a <details> that needs no script. Nothing is dropped.
                $firstRows = array_slice($attributes['rows'], 0, 7);
                $moreRows = array_slice($attributes['rows'], 7);
            @endphp
            @include('sites.prokat.partials.attribute-rows', ['rows' => $firstRows])
            @if ($moreRows !== [])
                <details class="attributes-more">
                    <summary>{{ __('sites.product.attributes_all', ['count' => count($moreRows)]) }}</summary>
                    @include('sites.prokat.partials.attribute-rows', ['rows' => $moreRows])
                </details>
            @endif
        </section>
    @elseif ($attributes['type'] !== null)
        <p class="product-type">{{ __('sites.product.type') }}: {{ $attributes['type'] }}</p>
    @endif

    {{-- P-339: production's seo-product-guide.html: one link to an article, picked per category (ProductGuide). --}}
    <aside class="seo-context-links seo-product-guide" aria-labelledby="seo-product-guide-title">
        <h2 id="seo-product-guide-title">{{ __('sites.product.guide') }}</h2>
        @if ($guide['ukrainianOnly'] && app()->getLocale() !== 'uk')
            <p class="hint">{{ __('sites.product.guide_ukrainian') }}</p>
        @endif
        <a href="{{ $guide['url'] }}">{{ $guide['title'] }}</a>
    </aside>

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
@endsection
