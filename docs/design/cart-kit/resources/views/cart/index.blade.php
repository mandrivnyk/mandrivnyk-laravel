<!doctype html>
<html lang="uk">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Кошик — Мандрівник</title>
    <link rel="stylesheet" href="{{ asset('vendor/mandrivnyk-cart/cart.css') }}">
    <script src="{{ asset('vendor/mandrivnyk-cart/cart.js') }}" defer></script>
</head>
<body class="mc">
<div class="mc-shell" data-cart>
    <header class="mc-header">
        <div class="mc-top">
            <a class="mc-icon" href="{{ $links['catalog'] }}" aria-label="Каталог">☰</a>
            <a class="mc-brand" href="{{ $links['home'] }}">
                @if(!empty($logoUrl))<img src="{{ $logoUrl }}" alt="Мандрівник" width="150" height="64">
                @else<span class="mc-brand-mark" aria-hidden="true">△</span><span>Мандрівник<small>туристичне спорядження</small></span>@endif
            </a>
            <a class="mc-icon" href="{{ $links['search'] }}" aria-label="Пошук">⌕</a>
            <a class="mc-icon mc-cart-link" href="#cart-title" aria-label="Кошик"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 3h3l3 13h11l3-9H6M9 21h.01M18 21h.01"/></svg><span data-count>{{ count($items) }}</span></a>
        </div>
        <div class="mc-contact">
            <a class="mc-phone" href="tel:+380936624936">093-662-49-36</a>
            <nav class="mc-messengers" aria-label="Месенджери">
                @foreach(['viber' => 'Viber', 'telegram' => 'Telegram', 'whatsapp' => 'WhatsApp'] as $key => $name)
                    @if(!empty($links[$key]))<a class="mc-messenger mc-{{ $key }}" href="{{ $links[$key] }}" aria-label="{{ $name }}">{{ $name }}</a>
                    @else<span class="mc-messenger mc-{{ $key }}" aria-disabled="true" title="Додайте посилання у конфігурації">{{ $name }}</span>@endif
                @endforeach
            </nav>
        </div>
        <div class="mc-meta"><span>Буча · Нова пошта</span><a href="{{ $links['login'] }}">Вхід</a><nav aria-label="Мова"><a href="{{ $links['uk'] }}" lang="uk" aria-current="page">УКР</a><span> | </span><a href="{{ $links['ru'] }}" lang="ru">РУС</a></nav></div>
    </header>
    <main>
        <div class="mc-title"><h1 id="cart-title">Кошик</h1><span class="mc-badge">Позицій: <b data-count>{{ count($items) }}</b></span></div>
        @if($errors->any())<div role="alert" class="mc-errors"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
        <noscript><p class="mc-errors">Для інтерактивного кошика увімкніть JavaScript.</p></noscript>
        <form method="POST" action="{{ $links['checkout'] ?? '' }}" data-cart-form>
            @csrf
            <label class="mc-select-all"><input type="checkbox" data-select-all> Вибрати все</label>
            <div class="mc-layout"><div>
            @foreach(['rental' => 'Оренда', 'purchase' => 'Купівля'] as $type => $heading)
                <section class="mc-section" data-section="{{ $type }}" aria-labelledby="heading-{{ $type }}">
                    <div class="mc-section-title"><h2 id="heading-{{ $type }}">{{ $heading }}</h2><span>Позицій: <b data-section-count>{{ count(array_filter($items, fn($item) => $item['type'] === $type)) }}</b></span></div>
                    @foreach($items as $item)
                        @if($item['type'] === $type)
                            @include('cart.item', ['item' => $item])
                        @endif
                    @endforeach
                    <p class="mc-empty" data-section-empty hidden>У цьому розділі немає товарів.</p>
                    <div class="mc-subtotal"><span>Разом {{ $type === 'rental' ? 'оренда' : 'купівля' }}</span><strong data-subtotal>—</strong><small data-unselected hidden>Товари не вибрані</small></div>
                    @if($type === 'rental')
                    <aside class="mc-deposit" data-deposit hidden>
                        <h3>Застава — окремо</h3>
                        <p><b data-deposit-cash>—</b><br>або водійське посвідчення + <span data-deposit-document>—</span><br>або біометричний закордонний паспорт + <span data-deposit-document>—</span></p>
                        <small>Не входить у вартість оренди. Повертається після повернення спорядження.</small>
                    </aside>
                    @endif
                </section>
            @endforeach
            <div class="mc-secondary">
                @if(!empty($links['share']))<a href="{{ $links['share'] }}">↗ Поділитися кошиком</a>@endif
                <a href="{{ $links['catalog'] }}">‹ Продовжити вибір</a>
            </div>
            </div>
            <aside class="mc-checkout" aria-label="Підсумок">
                <div class="mc-summary"><div><span>Вибрано позицій: <b data-selected-count>0</b></span><small>Разом без застави</small></div><strong data-total>0 грн</strong></div>
                <button class="mc-primary" type="submit" data-submit data-ready="{{ !empty($links['checkout']) ? '1' : '0' }}" disabled>Оформити заявку (<span data-selected-count>0</span>) →</button>
                @if(empty($links['checkout']))<small class="mc-integration-note">Демонстрація верстки · оформлення ще не підключене</small>@endif
            </aside></div>
            <p class="mc-sr" role="status" aria-live="polite" data-status></p>
        </form>
    </main>
</div>
</body></html>
