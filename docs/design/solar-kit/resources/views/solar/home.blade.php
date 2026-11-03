<!doctype html><html lang="uk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#faf4ec"><title>Мандрівник — прокат і продаж спорядження</title><link rel="stylesheet" href="{{ asset('vendor/mandrivnyk-solar') }}/solar.css"><script src="{{ asset('vendor/mandrivnyk-solar') }}/solar.js" defer></script></head>
<body class="sn"><a class="sn-skip" href="#main">Перейти до вмісту</a>
<div class="sn-container">
<header class="sn-header">
 <div class="sn-utility"><span>⌖ Буча · Самовивіз за домовленістю · Доставка Новою поштою</span><nav aria-label="Інформація"><a href="{{ $links['rules'] }}">Правила прокату</a><a href="{{ $links['delivery'] }}">Доставка і оплата</a><a href="{{ $links['contacts'] }}">Контакти</a></nav></div>
 <div class="sn-header-main"><a class="sn-logo" href="{{ $links['home'] }}"><img src="{{ asset('vendor/mandrivnyk-solar') }}/logo.svg" alt="Мандрівник — на головну" width="250" height="52"></a>
 <form class="sn-search" action="{{ $links['search'] }}" method="GET" role="search"><label class="sn-sr" for="search">Пошук спорядження</label><input id="search" name="q" type="search" placeholder="Пошук спорядження" required><button aria-label="Шукати"><svg class="sn-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="10" cy="10" r="6"/><path d="m15 15 5 5"/></svg></button></form>
 <div class="sn-contacts"><a class="sn-phone" href="tel:+380936624936">093-662-49-36</a><nav class="sn-messengers" aria-label="Месенджери"><a class="sn-viber" href="viber://chat?number=%2B380936624936" aria-label="Написати у Viber">Vi</a>{{ $links['telegram'] }}<a class="sn-whatsapp" href="https://wa.me/380936624936" aria-label="Написати у WhatsApp">Wa</a></nav></div>
 <div class="sn-account"><a href="{{ $links['login'] }}"><svg class="sn-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="7" r="4"/><path d="M4 22v-3a8 8 0 0 1 16 0v3"/></svg><span>Вхід</span></a><a href="{{ $links['cart'] }}"><svg class="sn-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 3h3l3 13h11l3-9H6M9 21h.01M18 21h.01"/></svg><span>Кошик <b>({{ $cartCount }})</b></span></a><nav class="sn-languages" aria-label="Мова"><a href="{{ $links['uk'] }}" lang="uk" aria-current="page">УКР</a><a href="{{ $links['ru'] }}" lang="ru">РУС</a></nav></div></div>
 <nav class="sn-nav" aria-label="Основна навігація"><a class="sn-button" href="{{ $links['catalog'] }}"><svg class="sn-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 5h18M3 12h18M3 19h18"/></svg> Каталог</a><button class="sn-menu-toggle" type="button" aria-expanded="false" aria-controls="nav-links" data-menu-toggle>Меню <svg class="sn-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 5h18M3 12h18M3 19h18"/></svg></button><div class="sn-nav-links" id="nav-links"><a href="{{ $links['kits'] }}">Комплекти для походу</a><a href="{{ $links['sale'] }}">Купити спорядження</a><a href="{{ $links['repair'] }}">Ремонт</a></div></nav>
</header>
<main id="main">
<section class="sn-hero" aria-labelledby="hero-title"><img src="{{ asset('vendor/mandrivnyk-solar') }}/hero.png" alt="Намет і мандрівник на гірському схилі на світанку" width="1536" height="1024" fetchpriority="high"><div class="sn-hero-content"><p class="sn-eyebrow">Люди. Гори. Світанки.</p><h1 id="hero-title">Спорядження для твоєї наступної пригоди</h1><p>Намети, спальники та рюкзаки напрокат.<br>Самовивіз у Бучі та доставка Україною.</p><div class="sn-hero-actions"><a class="sn-button" href="{{ $links['catalog'] }}">Обрати спорядження</a><a class="sn-button sn-outline" href="{{ $links['kits'] }}">Готові комплекти</a></div></div></section>
<form class="sn-dates" action="{{ $links['catalog'] }}" method="GET" data-dates><div><label for="start-date">Дата отримання</label><input id="start-date" type="date" name="start_date" required></div><div><label for="end-date">Дата повернення</label><input id="end-date" type="date" name="end_date" required></div><button class="sn-button">Показати спорядження <svg class="sn-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12h18m-7-7 7 7-7 7"/></svg></button><p class="sn-date-error" aria-live="polite" data-date-error></p></form>
<section class="sn-section"><div class="sn-heading"><h2>Популярні категорії</h2></div><div class="sn-categories">@foreach($categories as $category)
@include('solar.partials.category')
@endforeach</div></section>
<section class="sn-section"><div class="sn-heading"><h2>Готові комплекти для походу</h2></div><div class="sn-kits">@foreach($kits as $kit)
@include('solar.partials.kit')
@endforeach</div></section>
<section class="sn-section"><div class="sn-heading"><h2>Спорядження для ваших мандрівок</h2><a href="{{ $links['catalog'] }}">Увесь каталог →</a></div><div class="sn-products">@foreach($products as $product)
@include('solar.partials.product')
@endforeach</div><p class="sn-weekend">Вікенд: з п’ятниці до понеділка — оплата за 2 доби.</p></section>
<section class="sn-how"><h2>Як працює прокат</h2><ol><li><b>01</b><span>Оберіть спорядження та дати</span></li><li><b>02</b><span>Узгодьте отримання</span></li><li><b>03</b><span>Поверніть після подорожі</span></li></ol></section>
<section class="sn-prices"><h2>Ціни прокату</h2><p>Порівняйте тарифи за різні терміни оренди.</p><a class="sn-button" href="{{ $links['prices'] }}">Усі ціни →</a></section>
<section class="sn-faq-section sn-section"><h2>Питання та відповіді</h2><div>@foreach($faqs as $faq)
@include('solar.partials.faq')
@endforeach</div></section>
<section class="sn-section"><div class="sn-heading"><h2>Корисне перед походом</h2></div><div class="sn-articles">@foreach($articles as $article)
@include('solar.partials.article')
@endforeach</div></section>
</main>
<footer class="sn-footer"><div><a class="sn-logo" href="{{ $links['home'] }}"><img src="{{ asset('vendor/mandrivnyk-solar') }}/logo.svg" alt="Мандрівник" width="220" height="46"></a><p>Прокат і продаж туристичного спорядження</p></div><div><a class="sn-phone" href="tel:+380936624936">093-662-49-36</a><p>Буча · Доставка Новою поштою</p></div><nav aria-label="Інформація у футері"><a href="{{ $links['rules'] }}">Правила прокату</a><a href="{{ $links['delivery'] }}">Доставка і оплата</a><a href="{{ $links['contacts'] }}">Контакти</a><a href="{{ $links['privacy'] }}">Політика конфіденційності</a></nav></footer>
</div></body></html>