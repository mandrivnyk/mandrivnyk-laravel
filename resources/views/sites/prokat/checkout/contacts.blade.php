{{-- P-342: step 1 of the checkout, the contacts. Variables: $values (name, phone, email), $problems (field => code), $checkoutUrl,
     $cartUrl. A request, not a booking: the page says so and says nothing of the park (ADR 0010). --}}
@extends('sites.prokat.layouts.app', ['title' => __('sites.checkout.title'), 'noindex' => true])

@section('content')
    <h1>{{ __('sites.checkout.h1') }}</h1>
    @include('sites.prokat.checkout.steps')

    <form method="post" action="{{ $checkoutUrl }}" class="checkout__form" novalidate>
        @csrf
        <p class="checkout__field">
            <label for="checkout-name">{{ __('sites.checkout.name') }}</label>
            <input type="text" id="checkout-name" name="name" value="{{ $values['name'] }}" maxlength="255" autocomplete="name" required>
            @isset($problems['name'])<span class="checkout__error" role="alert">{{ __('sites.checkout.errors.'.$problems['name']) }}</span>@endisset
        </p>
        <p class="checkout__field">
            <label for="checkout-phone">{{ __('sites.checkout.phone') }}</label>
            <input type="tel" id="checkout-phone" name="phone" value="{{ $values['phone'] }}" maxlength="32" autocomplete="tel" required>
            @isset($problems['phone'])<span class="checkout__error" role="alert">{{ __('sites.checkout.errors.'.$problems['phone']) }}</span>@endisset
        </p>
        <p class="checkout__field">
            <label for="checkout-email">{{ __('sites.checkout.email') }}</label>
            <input type="email" id="checkout-email" name="email" value="{{ $values['email'] }}" maxlength="255" autocomplete="email">
            @isset($problems['email'])<span class="checkout__error" role="alert">{{ __('sites.checkout.errors.'.$problems['email']) }}</span>@endisset
        </p>
        <p class="checkout__actions">
            <a href="{{ $cartUrl }}">{{ __('sites.checkout.to_cart') }}</a>
            <button type="submit">{{ __('sites.checkout.next') }}</button>
        </p>
    </form>
@endsection
