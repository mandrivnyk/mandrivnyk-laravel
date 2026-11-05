<!doctype html>
<html lang="uk">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#faf4ec">@include('mandrivnyk-home.partials.seo')<link rel="stylesheet" href="{{ asset('vendor/mandrivnyk-home/home.css') }}"><script src="{{ asset('vendor/mandrivnyk-home/home.js') }}" defer></script></head>
<body class="solar"><a class="skip" href="#main">Перейти до вмісту</a>
@include('mandrivnyk-home.partials.header')
<main id="main" class="container">
<section class="hero" aria-labelledby="hero-title"><img class="hero-photo" src="{{ asset('vendor/mandrivnyk-home/hero.webp') }}" alt="Світанок у горах, намет та мандрівник" width="1536" height="1024" fetchpriority="high"><div class="hero-copy"><p class="eyebrow"><span></span> ЛЮДИ. ГОРИ. СВІТАНКИ.</p><h1 id="hero-title">Прокат спорядження <br>для твоєї наступної пригоди</h1><p class="hero-description">Намети, спальники та рюкзаки напрокат.<br>Самовивіз у Бучі та доставка Україною.</p><div class="hero-actions"><a class="button" href="{{ $links['catalog'] }}">Обрати спорядження <svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-arrow"></use></svg></a><a class="button button-outline" href="{{ $links['kits'] }}">Готові комплекти</a></div></div></section>
<form class="finder" action="{{ $links['catalog'] }}" method="get" data-dates><div class="field"><label for="start-date">Дата отримання</label><input id="start-date" type="date" name="start_date" required></div><div class="field"><label for="end-date">Дата повернення</label><input aria-describedby="date-error" id="end-date" type="date" name="end_date" required></div><button class="button" type="submit">Знайти спорядження <svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-search"></use></svg></button><p class="form-error" id="date-error" role="status" data-date-error></p></form>
<div class="benefits"><div><svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-shield"></use></svg><span><b>Перевірене спорядження</b><small>Готове до вашого маршруту</small></span></div><div><svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-clock"></use></svg><span><b>Оплата за дні прокату</b><small>Обирайте зручний термін</small></span></div><div><svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-box"></use></svg><span><b>Доставка Новою поштою</b><small>Або самовивіз у Бучі</small></span></div><div><svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-mountain"></use></svg><span><b>Допоможемо обрати</b><small>Під вашу подорож</small></span></div></div>
<section class="section" id="categories"><div class="section-heading"><div><p class="eyebrow">УСЕ ДЛЯ ВАШОЇ ПОДОРОЖІ</p><h2>Популярні категорії</h2></div><a class="text-link" href="{{ $links['catalog'] }}">Увесь каталог <svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-arrow"></use></svg></a></div><div class="categories">
@foreach($categories as $category)
@include('mandrivnyk-home.partials.category')
@endforeach
</div></section>
<section class="section"><div class="section-heading"><div><p class="eyebrow">МЕНШЕ ЗБОРІВ. БІЛЬШЕ ВРАЖЕНЬ.</p><h2>Готові комплекти для походу</h2></div><a class="text-link" href="{{ $links['kits'] }}">Усі комплекти <svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-arrow"></use></svg></a></div><div class="kits">
@foreach($kits as $kit)
@include('mandrivnyk-home.partials.kit')
@endforeach
</div></section>
<section class="section" id="gear"><div class="section-heading"><div><p class="eyebrow">БЕРІТЬ ІЗ СОБОЮ</p><h2>Спорядження для ваших мандрівок</h2></div><a class="text-link" href="{{ $links['catalog'] }}">Обрати своє <svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-arrow"></use></svg></a></div><div class="products">
@foreach($products as $product)
@include('mandrivnyk-home.partials.product')
@endforeach
</div><div class="weekend"><svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-clock"></use></svg><p><b>Вихідні довші, ніж здається.</b> Отримання у п’ятницю, повернення у понеділок — оплата за 2 доби.</p><a href="{{ $links['rules'] }}">Умови ↗</a></div></section>
<section class="how section"><div><p class="eyebrow">ПРОСТІШЕ, НІЖ ЗДАЄТЬСЯ</p><h2>Як працює прокат</h2><a class="text-link" href="{{ $links['rules'] }}">Як працює прокат <svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-arrow"></use></svg></a></div><ol><li><span class="step">01</span><h3>Оберіть своє</h3><p>Спорядження, дати та кількість. Зберіть усе потрібне в одному кошику.</p></li><li><span class="step">02</span><h3>Отримайте спорядження</h3><p>Узгодьте заявку. Заберіть у Бучі або отримайте Новою поштою.</p></li><li><span class="step">03</span><h3>Вирушайте назустріч</h3><p>Повертайтеся зі спогадами. Спорядження поверніть чистим і сухим.</p></li></ol></section>
<section class="price-banner"><div class="price-art"><svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-mountain"></use></svg></div><div><p class="eyebrow">ПЛАНУЙТЕ БЮДЖЕТ ЗАЗДАЛЕГІДЬ</p><h2>Ціни прокату</h2><p>Тарифи за термінами оренди та умови застави — в одному місці.</p></div><a class="button button-light" href="{{ $links['prices'] }}">Переглянути ціни <svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-arrow"></use></svg></a></section>
<section class="section faq-layout"><div><p class="eyebrow">ДОБРЕ ЗНАТИ ПЕРЕД СТАРТОМ</p><h2>Питання та відповіді</h2><p>Допоможемо зі спорядженням<br>і підготовкою до подорожі.</p><a class="phone" href="tel:+380936624936">093-662-49-36</a><a class="text-link" href="{{ $links['faq'] }}">Усі запитання <svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-arrow"></use></svg></a></div><div class="faqs">
@foreach($faqs as $faq)
@include('mandrivnyk-home.partials.faq')
@endforeach
<details><summary>Чи можна купити спорядження?<span>+</span></summary><p>Так, у каталозі є нове та вживане спорядження. Доступні варіанти й ціни зазначені на сторінці товару. Оренда й купівля відображаються окремо в кошику.</p></details>
</div></section>
<section class="section journal"><div class="section-heading"><div><p class="eyebrow">НОТАТКИ МАНДРІВНИКА</p><h2>Корисне перед походом</h2></div><a class="text-link" href="{{ $links['blog'] }}">До блогу <svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-arrow"></use></svg></a></div><div class="articles">
@foreach($articles as $article)
@include('mandrivnyk-home.partials.article')
@endforeach
</div></section>

</main>
@include('mandrivnyk-home.partials.footer')
<div class="toast" role="status" aria-live="polite" data-toast></div>
</body></html>