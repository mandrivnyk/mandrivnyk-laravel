<!doctype html><html lang="uk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#faf4ec"><title>Кошик — Mandrivnyk</title><link rel="stylesheet" href="{{ asset('vendor/mandrivnyk-cart-solar/solar.css') }}"><link rel="stylesheet" href="{{ asset('vendor/mandrivnyk-cart-solar/category.css') }}"><link rel="stylesheet" href="{{ asset('vendor/mandrivnyk-cart-solar/cart.css') }}"><script src="{{ asset('vendor/mandrivnyk-cart-solar/cart.js') }}" defer></script></head><body class="sn ct sc"><a class="sn-skip" href="#main">Перейти до вмісту</a><div class="sn-container">
@include('mandrivnyk-cart-solar.partials.header')
<div class="sc-layout">@include('mandrivnyk-cart-solar.partials.sidebar')<main id="main" data-cart data-demo="{{ $demo }}" data-share-url="{{ $shareUrl }}">
<nav class="ct-breadcrumbs" aria-label="Хлібні крихти"><a href="{{ $links['home'] }}">Головна</a> / <span aria-current="page">Кошик</span></nav><div class="sc-heading"><h1>Кошик</h1><span><b data-position-count>{{ $cartCount }}</b> позиції</span></div>
@if($errors->any())<div class="sc-error" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
<div class="sc-global-error" role="alert" tabindex="-1"></div>
<div class="sc-selection"><label><input type="checkbox" id="select-all" checked> <span data-select-label>Зняти все</span></label><span>Вибрано <b data-selected-count>{{ $summary['selected'] }}</b> з <b data-position-count>{{ $cartCount }}</b> позицій</span></div>
<div class="sc-empty" hidden><h2>Ваш кошик порожній</h2><p>Оберіть спорядження для наступної подорожі.</p><a class="sn-button" href="{{ $links['catalog'] }}">Перейти до каталогу</a></div>
<div class="sc-cart-grid"><div class="sc-items">
@foreach($groups as $group)<section class="sc-group" data-group="{{ $group['type'] }}"><div class="sc-section-heading"><h2>{{ $group['title'] }}</h2><span>Позицій: <b data-group-count>{{ count($group['items']) }}</b></span></div>
@foreach($group['items'] as $item)@include('mandrivnyk-cart-solar.partials.item')@endforeach
<p class="sc-group-empty" hidden>У цьому розділі поки немає товарів.</p>
<div class="sc-subtotal"><span>Разом {{ $group['title'] }}</span><strong data-group-total>{{ number_format($group['total'], 0, ',', ' ') }} грн</strong></div>
@if($group['type'] == 'rent')<div class="sc-deposit" data-deposit-box><h3>Застава — окремо</h3><p><b data-deposit>{{ number_format($summary['deposit'], 0, ',', ' ') }} грн</b></p><p>АБО водійське посвідчення + <b data-document-deposit>{{ number_format($summary['documentDeposit'], 0, ',', ' ') }} грн</b></p><p>АБО біометричний закордонний паспорт + <b data-document-deposit>{{ number_format($summary['documentDeposit'], 0, ',', ' ') }} грн</b></p><small>Застава повертається та не входить у вартість оренди. Умови стосуються вибраних товарів.</small></div>@endif
</section>@endforeach
<div class="sc-links"><button type="button" data-share>↗ Поділитися кошиком</button><a href="{{ $links['catalog'] }}">← Продовжити вибір</a></div>
</div>
@include('mandrivnyk-cart-solar.partials.summary')
</div></main><div class="sc-blog">@include('mandrivnyk-cart-solar.partials.blog')</div></div>
@include('mandrivnyk-cart-solar.partials.footer')
</div>
<div class="sc-mobile-bar"><a href="#cart-summary" aria-label="Переглянути деталізацію суми"><strong data-selected-total>{{ number_format($summary['total'], 0, ',', ' ') }} грн</strong><small>без застави · Деталі ↑</small></a><button class="sn-button" type="submit" form="cart-checkout" data-checkout>Оформити (<span data-selected-count>{{ $summary['selected'] }}</span>)</button></div>
<div class="sc-undo" role="status" hidden><span>Товар видалено.</span><button type="button" data-undo>Повернути</button></div>
<dialog id="share-dialog" aria-labelledby="share-title"><h2 id="share-title">Поділитися кошиком</h2><p>Склад і дати без особистих даних.</p><label>Посилання<input id="share-link" type="url" readonly></label><div><button type="button" data-copy class="sn-button">Копіювати</button><button type="button" data-share-close>Закрити</button></div><p data-share-status role="status"></p></dialog>
</body></html>