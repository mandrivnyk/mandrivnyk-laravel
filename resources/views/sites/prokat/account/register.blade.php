{{-- P-423: registration - name, address, password. No phone here (the claim of old orders is P-426). Variables: $values, $problems, $urls. --}}
@extends('sites.prokat.layouts.app', ['title' => __('account.register.title'), 'noindex' => true])

@section('content')
    <h1>{{ __('account.register.h1') }}</h1>
    <form method="post" action="{{ $urls['register'] }}" class="checkout__form" novalidate>
        @csrf
        @include('sites.prokat.account.field', ['name' => 'name', 'type' => 'text', 'label' => __('account.fields.name'), 'value' => $values['name'], 'auto' => 'name'])
        @include('sites.prokat.account.field', ['name' => 'email', 'type' => 'email', 'label' => __('account.fields.email'), 'value' => $values['email'], 'auto' => 'email'])
        @include('sites.prokat.account.field', ['name' => 'password', 'type' => 'password', 'label' => __('account.fields.password'), 'auto' => 'new-password'])
        @include('sites.prokat.account.field', ['name' => 'password_confirmation', 'type' => 'password', 'label' => __('account.fields.password_confirmation'), 'auto' => 'new-password'])
        <p class="checkout__note">{{ __('account.register.note') }}</p>
        <p class="checkout__actions">
            <a href="{{ $urls['login'] }}">{{ __('account.register.to_login') }}</a>
            <button type="submit">{{ __('account.register.submit') }}</button>
        </p>
    </form>
@endsection
