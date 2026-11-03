<article class="sn-product">
 <a href="{{ $product['url'] }}" class="sn-product-image"><img src="{{ $product['image'] }}" alt="{{ $product['name'] }}" width="400" height="280" loading="lazy"></a>
 <div class="sn-product-title"><h3><a href="{{ $product['url'] }}">{{ $product['name'] }}</a></h3><p>{{ $product['description'] }}</p></div>
 <div class="sn-rental"><small>Оренда · за 2 доби</small><strong>{{ number_format($product['rent'], 0, ',', ' ') }} грн</strong></div>
 <p class="sn-deposit">Застава: {{ number_format($product['deposit'], 0, ',', ' ') }} грн · <a href="{{ $links['rules'] }}">Умови</a></p>
 <a class="sn-button" href="{{ $product['rent_url'] }}">Обрати дати</a>
 <div class="sn-buy"><strong>Купити б/в — {{ number_format($product['buy'], 0, ',', ' ') }} грн</strong><a class="sn-button sn-outline sn-small" href="{{ $product['buy_url'] }}">Купити</a></div>
</article>