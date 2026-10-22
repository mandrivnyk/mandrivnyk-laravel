{{-- P-423: the one page behind the sign-in. Not the cabinet (P-424): who is in, and the way out. Variables: $values (name, email), $urls. --}}
@extends('sites.prokat.layouts.app', ['title' => __('account.home.title'), 'noindex' => true])

@section('content')
    <h1>{{ __('account.home.h1', ['name' => $values['name']]) }}</h1>
    <p>{{ __('account.home.text', ['email' => $values['email']]) }}</p>
    <form method="post" action="{{ $urls['logout'] }}" class="checkout__form">
        @csrf
        <p class="checkout__actions"><button type="submit">{{ __('account.home.logout') }}</button></p>
    </form>
@endsection
