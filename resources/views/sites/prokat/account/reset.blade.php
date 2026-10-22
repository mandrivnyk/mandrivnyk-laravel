{{-- P-423: the new password, from the link of the letter. Variables: $values (email, token), $problems, $urls. --}}
@extends('sites.prokat.layouts.app', ['title' => __('account.reset.title'), 'noindex' => true])

@section('content')
    <h1>{{ __('account.reset.h1') }}</h1>
    <form method="post" action="{{ $urls['reset'] }}" class="checkout__form" novalidate>
        @csrf
        @include('sites.prokat.account.field', ['name' => 'email', 'type' => 'email', 'label' => __('account.fields.email'), 'value' => $values['email'], 'auto' => 'email'])
        @include('sites.prokat.account.field', ['name' => 'password', 'type' => 'password', 'label' => __('account.fields.password'), 'auto' => 'new-password'])
        @include('sites.prokat.account.field', ['name' => 'password_confirmation', 'type' => 'password', 'label' => __('account.fields.password_confirmation'), 'auto' => 'new-password'])
        <p class="checkout__actions"><button type="submit">{{ __('account.reset.submit') }}</button></p>
    </form>
@endsection
