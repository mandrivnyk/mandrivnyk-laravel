{{-- P-423: "look in your mail" - and the way to ask for the letter again. Variables: $values (email), $status, $urls. --}}
@extends('sites.prokat.layouts.app', ['title' => __('account.verify.title'), 'noindex' => true])

@section('content')
    <h1>{{ __('account.verify.h1') }}</h1>
    <p>{{ __('account.verify.text') }}</p>
    @if ($status === 'resent')
        <p class="checkout__note" role="status">{{ __('account.verify.resent') }}</p>
    @endif
    <form method="post" action="{{ $urls['resend'] }}" class="checkout__form" novalidate>
        @csrf
        @include('sites.prokat.account.field', ['name' => 'email', 'type' => 'email', 'label' => __('account.fields.email'), 'value' => $values['email'], 'auto' => 'email', 'problems' => []])
        <p class="checkout__actions"><button type="submit">{{ __('account.verify.resend') }}</button></p>
    </form>
@endsection
