{{-- P-342: the request is sent. The same page for anyone who opens it: it holds no order number (a number is a promise the new
     system cannot keep yet, P-100) and nothing of the park. --}}
@extends('sites.prokat.layouts.app', ['title' => __('sites.checkout.success.title'), 'noindex' => true])

@section('content')
    <div class="checkout__result">
        <h1>{{ __('sites.checkout.success.h1') }}</h1>
        <p>{{ __('sites.checkout.success.text') }}</p>
        <p><a href="{{ $homeUrl }}">{{ __('sites.checkout.home') }}</a></p>
    </div>
@endsection
