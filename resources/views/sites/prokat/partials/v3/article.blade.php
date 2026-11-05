{{-- P-629: a card of «Корисне перед походом» - a post of our blog (P-313). A post carries no picture of its
     own yet (P-631 gives it one), so the tile shows the kit's editorial ground until it does; the kit's
     `category` and `detail` lines are left out rather than invented. --}}
<a class="article" href="{{ $article['url'] }}">
    @php($scene = 'scene-'.($loop->index % 3))
    <div class="article-photo editorial-photo {{ $scene }}"></div>
    <div>
        <h3>{{ $article['name'] }}</h3>
        <span class="text-link">{{ __('sites.solar.read') }} <svg class="icon" aria-hidden="true"><use href="/images/solar/v3/icons.svg#mn-arrow"></use></svg></span>
    </div>
</a>
