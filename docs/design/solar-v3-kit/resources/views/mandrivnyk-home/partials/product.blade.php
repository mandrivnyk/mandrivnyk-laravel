<article class="product"><div class="product-top"><span class="product-badge">НАПРОКАТ</span><div><button class="icon-button" data-save="{{ $product['id'] }}" aria-label="Додати {{ $product['name'] }} в обране" aria-pressed="false"><svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-heart"></use></svg></button><a class="icon-button" href="{{ $links['compare'] }}" aria-label="Перейти до порівняння"><svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-compare"></use></svg></a></div></div><a class="product-photo" href="{{ $product['url'] }}" aria-label="{{ $product['name'] }}">
@if(!empty($product['image']))
<img src="{{ $product['image'] }}" alt="{{ $product['name'] }}" width="600" height="440" loading="lazy">
@else
<span class="gear-sprite gear-{{ $product['sprite'] }}" aria-hidden="true"></span>
@endif
</a><div class="product-body"><p class="product-spec">{{ $product['spec'] }}</p><h3><a href="{{ $product['url'] }}">{{ $product['name'] }}</a></h3><p class="product-description">{{ $product['description'] }}</p>
@if($product['rent'] !== null)
<div class="rental-price"><span>Оренда за 2 доби</span><strong>{{ number_format($product['rent'], 0, ',', ' ') }} <small>грн</small></strong></div><div class="deposit">Застава: {{ number_format($product['deposit'], 0, ',', ' ') }} грн <a href="{{ $links['rules'] }}" aria-label="Умови застави для {{ $product['name'] }}">Умови ↗</a></div>
@else
<div class="rental-price"><span>Ціна та застава</span><strong class="price-on-request">У каталозі</strong></div><div class="deposit">Залежить від обраної моделі</div>
@endif
<a class="button" href="{{ $product['rent_url'] }}">Обрати дати <svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-arrow"></use></svg></a>
@if($product['buy'] !== null)
<div class="buy-row"><span>Або купити б/в <b>{{ number_format($product['buy'], 0, ',', ' ') }} грн</b></span><a href="{{ $product['buy_url'] }}">Купити ↗</a></div>
@else
<div class="buy-row"><span>Шукаєте власне спорядження?</span><a href="{{ $product['buy_url'] }}">До магазину ↗</a></div>
@endif
</div></article>