{{-- P-342: step 2 of the checkout, the delivery. Variables: $values (method, city, branch_name, branch_address, address),
     $problems (field => code), $deliveryUrl, $checkoutUrl. The three ways are DeliveryMethod's three cases; the city and the
     branch are plain text (the reference book of Nova Poshta is P-343). Every field is shown, none is hidden by a script:
     only those of the chosen way are kept. --}}
@extends('sites.prokat.layouts.app', ['title' => __('sites.checkout.title'), 'noindex' => true])

@section('content')
    <h1>{{ __('sites.checkout.h1') }}</h1>
    @include('sites.prokat.checkout.steps')

    <form method="post" action="{{ $deliveryUrl }}" class="checkout__form" novalidate>
        @csrf
        <fieldset class="checkout__options">
            <legend>{{ __('sites.checkout.delivery_method') }}</legend>
            @foreach (['pickup', 'nova_poshta', 'address'] as $method)
                <label class="checkout__option">
                    <input type="radio" name="method" value="{{ $method }}" @checked($values['method'] === $method)>
                    {{ __('sites.checkout.method.'.$method) }}
                </label>
            @endforeach
            @isset($problems['method'])<span class="checkout__error" role="alert">{{ __('sites.checkout.errors.method') }}</span>@endisset
        </fieldset>

        <p class="checkout__field">
            <label for="checkout-city">{{ __('sites.checkout.city') }}</label>
            <input type="text" id="checkout-city" name="city" value="{{ $values['city'] }}" maxlength="255">
            @isset($problems['city'])<span class="checkout__error" role="alert">{{ __('sites.checkout.errors.'.$problems['city']) }}</span>@endisset
        </p>
        <p class="checkout__field">
            <label for="checkout-branch-name">{{ __('sites.checkout.branch_name') }}</label>
            <input type="text" id="checkout-branch-name" name="branch_name" value="{{ $values['branch_name'] }}" maxlength="255">
            @isset($problems['branch_name'])<span class="checkout__error" role="alert">{{ __('sites.checkout.errors.'.$problems['branch_name']) }}</span>@endisset
        </p>
        <p class="checkout__field">
            <label for="checkout-branch-address">{{ __('sites.checkout.branch_address') }}</label>
            <input type="text" id="checkout-branch-address" name="branch_address" value="{{ $values['branch_address'] }}" maxlength="255">
            @isset($problems['branch_address'])<span class="checkout__error" role="alert">{{ __('sites.checkout.errors.'.$problems['branch_address']) }}</span>@endisset
        </p>
        <p class="checkout__field">
            <label for="checkout-address">{{ __('sites.checkout.address') }}</label>
            <input type="text" id="checkout-address" name="address" value="{{ $values['address'] }}" maxlength="255">
            @isset($problems['address'])<span class="checkout__error" role="alert">{{ __('sites.checkout.errors.'.$problems['address']) }}</span>@endisset
        </p>
        <p class="checkout__note">{{ __('sites.checkout.delivery_hint') }}</p>

        <p class="checkout__actions">
            <a href="{{ $checkoutUrl }}">{{ __('sites.checkout.back') }}</a>
            <button type="submit">{{ __('sites.checkout.next') }}</button>
        </p>
    </form>
@endsection
