{{-- P-342: the request could not be written (a fault, never the park: nothing is refused for availability). The same page for anyone. --}}
@extends('sites.prokat.layouts.app', ['title' => __('sites.checkout.error.title'), 'noindex' => true])

@section('content')
    <div class="checkout__result">
        <h1>{{ __('sites.checkout.error.h1') }}</h1>
        <p>{{ __('sites.checkout.error.text') }}</p>
        <p><a href="{{ $cartUrl }}">{{ __('sites.checkout.to_cart') }}</a></p>
    </div>
@endsection
