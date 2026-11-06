{{-- P-629: a card of «Спорядження для ваших мандрівок», in the shape v3 draws it.

     Every number is the server's. The rent is the TARIFF for a named term (P-307, P-508) and the label says
     WHICH term - «за 2 доби» written over the price of another one is the quiet lie this project keeps
     paying for. The deposit is written by the one component the whole storefront uses (P-464/P-492), and
     «обране»/«порівняння» are the storefront's own buttons with the state the server already knows
     (P-591/P-599), not the kit's localStorage heart.

     The kit's `product-spec` and `product-description` are not here: a one-line specification and a
     sentence about the model are things our catalogue does not hold for a card, and inventing them is
     inventing content. --}}
<article class="product">
    <div class="product-top">
        <span class="product-badge">{{ __('sites.solar.badge_rent') }}</span>
        <div class="card-lists">
            <x-storefront.list-toggle list="favourites" :product="$product['id']" :active="\App\Modules\Sites\Support\GuestLists::has(\App\Modules\Sites\Support\GuestLists::FAVOURITES, $product['id'])" />
            <x-storefront.list-toggle list="compare" :product="$product['id']" :active="\App\Modules\Sites\Support\GuestLists::has(\App\Modules\Sites\Support\GuestLists::COMPARE, $product['id'])" />
        </div>
    </div>
    <a class="product-photo" href="{{ $product['url'] }}" aria-label="{{ $product['name'] }}">
        @if ($product['image'])
            <x-catalogue.picture :image="$product['image']" :alt="$product['name']" />
        @endif
    </a>
    <div class="product-body">
        <h3><a href="{{ $product['url'] }}">{{ $product['name'] }}</a></h3>
        @if ($product['rent'] !== null)
            <div class="rental-price">
                <span>{{ __('sites.solar.rent_for', ['days' => $product['rent_days']]) }}</span>
                <strong>{{ $money($product['rent']) }}</strong>
            </div>
        @endif
        @if ($product['deposit'] !== null)
            {{-- P-629, the owner's review of 06.11: the deposit of this shop is not a sum, it is a CHOICE -
                 the money, or a document and a smaller payment. The card used to print `only="sum"` and so
                 said «Застава: 500 грн», which is the one thing it is not. The component that writes it is
                 the storefront's single place for the phrase (P-464/P-492) and it brings its own
                 `<p class="deposit">` - the element the guards that walk every list look for - so the card
                 no longer wraps it in one of its own (a `<p>` inside a `<p>` is not markup).

                 This reverses the shape P-619 gave the card on 03.11, where the deposit was asked to be
                 SHORT. The owner has decided the other way round on 06.11; `ASoldThingTileTest` holds the
                 new claim and names the old one. --}}
            <x-storefront.deposit :sum="$product['deposit']" :terms="$v3Links['rules'] ?? null" />
        @endif
        <a class="button" href="{{ $product['url'] }}">{{ __('sites.solar.choose_dates') }} <svg class="icon" aria-hidden="true"><use href="/images/solar/v3/icons.svg#mn-arrow"></use></svg></a>
        @if ($product['sale'] !== null)
            <div class="buy-row">
                @include('sites.prokat.partials.sale-price', ['prices' => ['sale' => $product['sale']]])
                <a href="{{ $product['url'] }}">{{ __('sites.solar.buy') }}</a>
            </div>
        @else
            {{-- P-629 (the owner, 06.11): the two ways to buy stand on two ROWS, not side by side - what a
                 used piece costs, and under it what a new one costs. The new price is the first offer of
                 `NewForSale`, i.e. the very row «Що купити» would print on the product page; where there is
                 no such offer the line is not written at all.

                 They share a block of their own because a ROW of cards must line up (his tenth note): the
                 block keeps the height of two rows whether it holds one or two, so the «Купити» of one card
                 stands level with the next card's. --}}
            <div class="buy-rows">
                @if ($product['buy'] !== null)
                    <div class="buy-row">
                        <span>{{ __('sites.solar.buy_used', ['price' => $money($product['buy'])]) }}</span>
                        <a href="{{ $product['url'] }}">{{ __('sites.solar.buy') }}</a>
                    </div>
                @endif
                @if (($product['new_from'] ?? null) !== null)
                    <div class="buy-row buy-row--new">
                        <span>{{ __('sites.solar.buy_new', ['price' => $money($product['new_from'])]) }}</span>
                        <a href="{{ $product['url'] }}">{{ __('sites.solar.buy') }}</a>
                    </div>
                @endif
            </div>
        @endif
    </div>
</article>
