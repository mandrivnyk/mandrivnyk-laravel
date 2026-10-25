{{-- P-455: `data-earliest` (the first day that can be picked up) and `data-working-days` (Carbon weekdays) let the script fill the pickup field and check the dates it remembers; the server still judges every period.
     P-340: the rental calculator. Variables: $hasUsedPrice (P-389), $url (where it asks: POST, answers five numbers), $closedDates
     (list of Y-m-d, the shop's own closed dates, identical on every product page). It asks for a price and
     nothing else: no field here reads or shows the park (ADR 0010). Without JavaScript the form is simply
     inert. Words for the script travel as data attributes, in the page's language. --}}
@push('head')
    <script src="/js/calculator.js?v={{ filemtime(public_path('js/calculator.js')) }}" defer></script>
    <script src="/js/cart-add.js?v={{ filemtime(public_path('js/cart-add.js')) }}" defer></script>
@endpush

<section class="calculator"
         data-calculator
         data-url="{{ $url }}"
         data-closed-dates="{{ json_encode($closedDates) }}"
         data-earliest="{{ \App\Modules\Sites\Support\RentalDates::earliest() }}"
         data-working-days="{{ json_encode(\App\Modules\Rental\Calendar\DateRules::WORKING_DAYS) }}"
         data-currency="{{ __('sites.calculator.currency') }}"
         data-text-weekend="{{ __('sites.calculator.weekend') }}"
         data-text-past="{{ __('sites.calculator.past_corrected') }}"
         data-text-schedule="{{ __('sites.calculator.schedule_corrected') }}"
         data-text-weekend-moved="{{ __('sites.calculator.weekend_corrected') }}"
         data-text-closed="{{ __('sites.calculator.closed_chosen') }}"
         data-text-invalid="{{ __('sites.calculator.invalid') }}"
         data-text-or="{{ __('sites.calculator.or') }}"
         data-documents="{{ json_encode($depositDocuments ?? [], JSON_UNESCAPED_UNICODE) }}"
         data-text-failed="{{ __('sites.calculator.failed') }}">
    <h2>{{ __('sites.calculator.title') }}</h2>
    <p class="calculator__subtitle">{{ __('sites.calculator.subtitle') }}</p>
    <form class="calculator__form" onsubmit="return false">
        <label>{{ __('sites.calculator.from') }}
            <x-storefront.date-input name="from" required />
        </label>
        <label>{{ __('sites.calculator.to') }}
            <x-storefront.date-input name="to" required />
        </label>
        <label>{{ __('sites.calculator.quantity') }}
            <input type="number" name="quantity" min="1" step="1" value="1" required>
        </label>
    </form>
    @if ($closedDates !== [])
        <p class="calculator__closed">{{ __('sites.calculator.closed') }} {{ implode(', ', array_map(fn (string $date) => date('d.m.Y', strtotime($date)), $closedDates)) }}</p>
    @endif
    <p class="calculator__note" data-calculator-note hidden></p>
    <dl class="calculator__result" data-calculator-result hidden>
        <dt>{{ __('sites.calculator.price') }}</dt>
        <dd><strong data-calculator-total></strong></dd>
        <dt>{{ __('sites.calculator.unit') }}</dt>
        <dd data-calculator-unit></dd>
        <dt>{{ __('sites.calculator.days') }}</dt>
        <dd data-calculator-days></dd>
        <dt>{{ __('sites.calculator.deposit') }}</dt>
        <dd><span data-calculator-deposit></span> <span data-calculator-deposit-docs></span></dd>
    </dl>
    {{-- P-389: legacy's buyTitle and buy. Printed only for a product that has a used price; the script shows it when the answer says `offer`. Words about the price, none about the park (ADR 0010). --}}
    @if ($hasUsedPrice)
        <div class="calculator__offer" data-calculator-offer hidden>
            <strong>{{ __('sites.calculator.offer_title') }}</strong>
            <p>{{ __('sites.calculator.offer_text') }}</p>
        </div>
    @endif
    {{-- P-341: puts the calculator's dates and quantity into the cart (public/js/cart-add.js fills the hidden fields). No token: this page has no session; see SitesServiceProvider. --}}
    <form method="post" action="{{ $cartAddUrl }}" data-cart-add>
        <input type="hidden" name="product" value="{{ $cartProduct }}">
        <input type="hidden" name="from" value="">
        <input type="hidden" name="to" value="">
        <input type="hidden" name="quantity" value="1">
        <button type="submit" class="btn">{{ __('sites.cart.add') }}</button>
    </form>
</section>
