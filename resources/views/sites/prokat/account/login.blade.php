{{-- P-423: sign-in. Variables: $values (email), $problems, $status, $urls, $resend (optional: the address is not confirmed). --}}
@extends('sites.prokat.layouts.app', ['title' => __('account.login.title'), 'noindex' => true])

@section('content')
    <h1>{{ __('account.login.h1') }}</h1>
    @if (in_array($status, ['verified', 'reset'], true))
        <p class="checkout__note" role="status">{{ __('account.login.status.'.$status) }}</p>
    @endif
    <form method="post" action="{{ $urls['login'] }}" class="checkout__form" novalidate>
        @csrf
        @include('sites.prokat.account.field', ['name' => 'email', 'type' => 'email', 'label' => __('account.fields.email'), 'value' => $values['email'], 'auto' => 'email'])
        @include('sites.prokat.account.field', ['name' => 'password', 'type' => 'password', 'label' => __('account.fields.password'), 'auto' => 'current-password'])
        <p class="checkout__field"><label><input type="checkbox" name="remember" value="1"> {{ __('account.login.remember') }}</label></p>
        @if (!empty($resend))
            <p class="checkout__note"><a href="{{ $urls['verify'] }}">{{ __('account.login.resend') }}</a></p>
        @endif
        <p class="checkout__actions">
            <a href="{{ $urls['forgot'] }}">{{ __('account.login.forgot') }}</a>
            <a href="{{ $urls['register'] }}">{{ __('account.login.to_register') }}</a>
            <button type="submit">{{ __('account.login.submit') }}</button>
        </p>
    </form>
@endsection
