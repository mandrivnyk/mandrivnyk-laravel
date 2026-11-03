<!doctype html><html lang="uk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#faf4ec"><title>{{ $product['title'] }} — Mandrivnyk</title><link rel="stylesheet" href="{{ asset('vendor/mandrivnyk-product/solar.css') }}"><link rel="stylesheet" href="{{ asset('vendor/mandrivnyk-product/category.css') }}"><link rel="stylesheet" href="{{ asset('vendor/mandrivnyk-product/product.css') }}"><script src="{{ asset('vendor/mandrivnyk-product/product.js') }}" defer></script></head><body class="sn ct pd"><a class="sn-skip" href="#main">Перейти до вмісту</a><div class="sn-container">
@include('mandrivnyk-product.partials.header')
<div class="ct-layout">@include('mandrivnyk-product.partials.sidebar')<main id="main">
<nav class="ct-breadcrumbs" aria-label="Хлібні крихти"><a href="{{ $links['home'] }}">Головна</a> / <a href="{{ $links['catalog'] }}">Прокат туристичного спорядження</a> / <a href="{{ $links['category'] }}">Прокат наметів</a> / <a href="{{ $subcategories[1]['url'] }}">2-м намети</a></nav>
<h1>{{ $product['title'] }}</h1>
@if($errors->any())<div role="alert" class="pd-error">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
<div class="pd-top"><div>
@include('mandrivnyk-product.partials.gallery')
<p class="pd-description">{{ $product['description'] }}</p>
<nav class="pd-tags" aria-label="Мітки"><a href="{{ $links['category'] }}">Намети Terra Incognita</a><a href="{{ $links['catalog'] }}">Прокат наметів та спальних мішків</a></nav>
</div><div>@include('mandrivnyk-product.partials.rental')
@include('mandrivnyk-product.partials.purchase')
<div class="ct-personal-actions"><button type="button" data-action="favorite" aria-pressed="false">♡ Обране</button><button type="button" data-action="compare" aria-pressed="false">▥ Порівняння</button></div>
</div></div>
@include('mandrivnyk-product.partials.details')
</main></div>@include('mandrivnyk-product.partials.footer')</div>
<div class="pd-mobile-bar"><a class="sn-button" href="#rental" data-mobile-cta>Обрати дати</a></div>
<dialog id="pd-zoom" aria-label="Збільшене фото"><button type="button" data-close-zoom aria-label="Закрити фото">×</button><img alt=""></dialog>
</body></html>