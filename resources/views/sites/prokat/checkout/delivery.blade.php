{{-- P-342: step 2 of the checkout, the delivery. Variables: $values (method, city, branch_name, branch_address, address),
     $problems (field => code), $deliveryUrl, $checkoutUrl. The three ways are DeliveryMethod's three cases; the city and the
     branch are text fields. Every field is shown, none is hidden by a script: only those of the chosen way are kept.
     P-343: $directory is true when our copy of the carrier's directory is fresh. Then the city and the branch fields can
     be picked from lists (public/js/checkout-delivery.js, which asks OUR two addresses, never the carrier) and two hidden
     keys, $refs, carry the pick. P-353: data-np-lang is the language of the page (the lists come in it); #np-ambiguous is
     shown by the script only when two rows have the same text and nothing was picked. When it is false there is no script, no hidden key and no list: the fields are plain text
     and the request goes through all the same. --}}
@extends('sites.prokat.layouts.app', ['title' => __('sites.checkout.title'), 'noindex' => true])

@section('content')
    <h1>{{ __('sites.checkout.h1') }}</h1>
    @include('sites.prokat.checkout.steps')

    <form method="post" action="{{ $deliveryUrl }}" class="checkout__form" novalidate
          @if ($directory) data-np-cities="/nova-poshta/cities/" data-np-branches="/nova-poshta/branches/" data-np-lang="{{ app()->getLocale() === 'ru' ? 'ru' : 'uk' }}" @endif>
        @csrf
        @if ($directory)
            <input type="hidden" name="city_ref" value="{{ $refs['city_ref'] }}">
            <input type="hidden" name="branch_ref" value="{{ $refs['branch_ref'] }}">
        @endif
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
        {{-- P-390: what each way means, said where it is chosen. The block of the chosen way stays, the other is hidden by
             the stylesheet alone (:has); where the browser does not know it, or nothing is chosen, both stay. The town is
             the shop location's address (PickupPlace), the words around it are this file's language. --}}
        <p class="checkout__note checkout__info" data-info="pickup">@if ($pickupTown){{ __('sites.checkout.pickup_place', ['town' => $pickupTown]) }}<br>@endif{{ __('sites.checkout.pickup_info') }}</p>
        <p class="checkout__note checkout__info" data-info="delivery">{{ __('sites.checkout.delivery_info') }}</p>

        {{-- P-398: every field belongs to one way (data-way), as the explanations above (data-info). The pickup has none; the
             stylesheet hides the fields of the ways not chosen, :has again, so without it all stay and delivery_hint says why. --}}
        <p class="checkout__field" data-way="nova_poshta">
            <label for="checkout-city">{{ __('sites.checkout.city') }}</label>
            <input type="text" id="checkout-city" name="city" value="{{ $values['city'] }}" maxlength="255">
            @isset($problems['city'])<span class="checkout__error" role="alert">{{ __('sites.checkout.errors.'.$problems['city']) }}</span>@endisset
        </p>
        <p class="checkout__field" data-way="nova_poshta">
            <label for="checkout-branch-name">{{ __('sites.checkout.branch_name') }}</label>
            <input type="text" id="checkout-branch-name" name="branch_name" value="{{ $values['branch_name'] }}" maxlength="255">
            @isset($problems['branch_name'])<span class="checkout__error" role="alert">{{ __('sites.checkout.errors.'.$problems['branch_name']) }}</span>@endisset
        </p>
        <p class="checkout__field" data-way="nova_poshta">
            <label for="checkout-branch-address">{{ __('sites.checkout.branch_address') }}</label>
            <input type="text" id="checkout-branch-address" name="branch_address" value="{{ $values['branch_address'] }}" maxlength="255">
            @isset($problems['branch_address'])<span class="checkout__error" role="alert">{{ __('sites.checkout.errors.'.$problems['branch_address']) }}</span>@endisset
        </p>
        <p class="checkout__field" data-way="address">
            <label for="checkout-address">{{ __('sites.checkout.address') }}</label>
            <input type="text" id="checkout-address" name="address" value="{{ $values['address'] }}" maxlength="255">
            @isset($problems['address'])<span class="checkout__error" role="alert">{{ __('sites.checkout.errors.'.$problems['address']) }}</span>@endisset
        </p>
        <p class="checkout__note" data-hint="fields">{{ __('sites.checkout.delivery_hint') }}</p>
        @if ($directory)
            <p class="checkout__note">{{ __('sites.checkout.np_hint') }}</p>
            <p class="checkout__note" id="np-ambiguous" role="status" hidden>{{ __('sites.checkout.np_ambiguous') }}</p>
            <datalist id="np-cities"></datalist>
            <datalist id="np-branches"></datalist>
        @endif

        <p class="checkout__actions">
            <a href="{{ $checkoutUrl }}">{{ __('sites.checkout.back') }}</a>
            <button type="submit">{{ __('sites.checkout.next') }}</button>
        </p>
    </form>
    @if ($directory)
        <script src="/js/checkout-delivery.js?v={{ filemtime(public_path('js/checkout-delivery.js')) }}" defer></script>
    @endif
@endsection
