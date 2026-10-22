{{-- P-423: ask for a link to a new password. Variables: $values (email), $problems, $urls, $sent (optional). The answer is the same for every address. --}}
@extends('sites.prokat.layouts.app', ['title' => __('account.forgot.title'), 'noindex' => true])

@section('content')
    <h1>{{ __('account.forgot.h1') }}</h1>
    @if (!empty($sent))
        <p class="checkout__note" role="status">{{ __('account.forgot.sent') }}</p>
    @endif
    <form method="post" action="{{ $urls['forgot'] }}" class="checkout__form" novalidate>
        @csrf
        @include('sites.prokat.account.field', ['name' => 'email', 'type' => 'email', 'label' => __('account.fields.email'), 'value' => $values['email'], 'auto' => 'email'])
        <p class="checkout__actions">
            <a href="{{ $urls['login'] }}">{{ __('account.forgot.to_login') }}</a>
            <button type="submit">{{ __('account.forgot.submit') }}</button>
        </p>
    </form>
@endsection
