{{-- P-619: a card of «Корисне перед походом» - our own blog (P-313). --}}
<a class="sn-article" href="{{ $article['url'] }}">
    @if ($article['image'])
        <x-catalogue.picture :image="$article['image']" alt="" />
    @endif
    <span><strong>{{ $article['name'] }}</strong><b aria-hidden="true">&rarr;</b></span>
</a>
