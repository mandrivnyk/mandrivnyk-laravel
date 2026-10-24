{{-- P-426: the buyer names the number of the old orders, once. The rule of P-422 decides what it hands over (HistoryClaim). P-432: $closures says which numbers are shut and whom to ask. Variables: $values (phone, name), $problems, $urls. --}}
@extends('sites.prokat.layouts.app', ['title' => __('account.claim.title'), 'noindex' => true])

@section('content')
    <h1>{{ __('account.claim.h1') }}</h1>
    @foreach ($closures as $closure)
        <p class="checkout__note" role="status" data-claim-closed="{{ $closure['state'] }}">{{ __('account.claim.closed.'.$closure['state'], ['tail' => substr($closure['phone_key'], -3)]) }}</p>
    @endforeach
    <p>{{ __('account.claim.text') }}</p>
    <form method="post" action="{{ $urls['claim'] }}" class="checkout__form" novalidate>
        @csrf
        <p class="checkout__field">
            <label for="account-phone">{{ __('account.claim.phone') }}</label>
            <input type="tel" id="account-phone" name="phone" value="{{ $values['phone'] }}" maxlength="32" autocomplete="tel" required>
            @isset($problems['phone'])<span class="checkout__error" role="alert">{{ __('account.errors.'.$problems['phone']) }}</span>@endisset
        </p>
        <p class="checkout__field">
            <label for="account-claim-name">{{ __('account.claim.name') }}</label>
            <input type="text" id="account-claim-name" name="name" value="{{ $values['name'] }}" maxlength="255" autocomplete="off">
            <span class="checkout__note">{{ __('account.claim.name_hint') }}</span>
            @isset($problems['name'])<span class="checkout__error" role="alert">{{ __('account.errors.'.$problems['name']) }}</span>@endisset
        </p>
        <fieldset class="checkout__field" data-claim-fact>
            <legend>{{ __('account.claim.fact_legend') }}</legend>
            <span class="checkout__note">{{ __('account.claim.fact_hint') }}</span>
            <label for="account-claim-order">{{ __('account.claim.order') }}</label>
            <input type="text" id="account-claim-order" name="order" value="{{ $values['order'] }}" maxlength="32" autocomplete="off">
            @isset($problems['order'])<span class="checkout__error" role="alert">{{ __('account.errors.'.$problems['order']) }}</span>@endisset
            <label for="account-claim-item">{{ __('account.claim.item') }}</label>
            <input type="text" id="account-claim-item" name="item" value="{{ $values['item'] }}" maxlength="255" autocomplete="off">
            @isset($problems['item'])<span class="checkout__error" role="alert">{{ __('account.errors.'.$problems['item']) }}</span>@endisset
            <label for="account-claim-month">{{ __('account.claim.month') }}</label>
            <input type="text" id="account-claim-month" name="month" value="{{ $values['month'] }}" maxlength="16" placeholder="06.2022" autocomplete="off">
            @isset($problems['month'])<span class="checkout__error" role="alert">{{ __('account.errors.'.$problems['month']) }}</span>@endisset
            @isset($problems['fact'])<span class="checkout__error" role="alert" data-claim-fact-error="{{ $problems['fact'] }}">{{ __('account.errors.'.$problems['fact']) }}</span>@endisset
        </fieldset>
        <p class="checkout__note">{{ __('account.claim.limit') }}</p>
        <p class="checkout__actions">
            <a href="{{ $urls['account'] }}">{{ __('account.claim.back') }}</a>
            <button type="submit">{{ __('account.claim.submit') }}</button>
        </p>
    </form>
@endsection
