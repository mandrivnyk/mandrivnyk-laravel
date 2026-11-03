<!doctype html><html lang="uk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#faf4ec"><title>Прокат наметів — Mandrivnyk</title><link rel="stylesheet" href="{{ asset('vendor/mandrivnyk-category/solar.css') }}"><link rel="stylesheet" href="{{ asset('vendor/mandrivnyk-category/category.css') }}"><script src="{{ asset('vendor/mandrivnyk-category/category.js') }}" defer></script></head><body class="sn ct"><a class="sn-skip" href="#main">Перейти до вмісту</a><div class="sn-container">
@include('mandrivnyk-category.partials.header')
<div class="ct-layout">@include('mandrivnyk-category.partials.sidebar')<main id="main">
@include('mandrivnyk-category.partials.intro')
@if($errors->any())<div class="ct-empty" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@include('mandrivnyk-category.partials.filters')
<section id="products" class="ct-products" aria-label="Намети у прокаті">@forelse($products as $product)@include('mandrivnyk-category.partials.product')@empty<div class="ct-empty"><h2>За цими параметрами товарів не знайдено</h2><a href="{{ $links['category'] }}">Скинути фільтри</a></div>@endforelse</section>
@if(!empty($nextPageUrl))<a class="sn-button sn-outline ct-more" href="{{ $nextPageUrl }}">Показати ще →</a>@endif
@include('mandrivnyk-category.partials.comparison')
@include('mandrivnyk-category.partials.editorial')
@include('mandrivnyk-category.partials.prices')
@include('mandrivnyk-category.partials.advice')
@include('mandrivnyk-category.partials.faq')
</main></div>@include('mandrivnyk-category.partials.footer')</div></body></html>