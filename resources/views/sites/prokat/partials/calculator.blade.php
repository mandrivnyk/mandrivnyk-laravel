{{-- P-569: legacy's rules of the two fields (prokat-v2.js:273, :290, :297): both carry `min` = the earliest day, and the script moves the return's `min` to the chosen pickup. The add button waiting while the pair is wrong is the OWNER's (30.10), not legacy's: there :499 darkens it only while a press is being handled (:498-575), never on date input.
     P-455: `data-earliest` (the first day that can be picked up) and `data-working-days` (Carbon weekdays) let the script fill the pickup field and check the dates it remembers; the server still judges every period.
     P-340: the rental calculator. Variables: $hasUsedPrice (P-389), $url (where it asks: POST, answers five numbers), $closedDates
     (list of Y-m-d, the shop's own closed dates, identical on every product page). It asks for a price and
     nothing else: no field here reads or shows the park (ADR 0010). Without JavaScript the form is simply
     inert. Words for the script travel as data attributes, in the page's language. --}}
{{-- P-624: what the SERVER answered for `?from=&to=&quantity=`, or nothing on a first visit. `$calculated`
     comes from the product page; a refusal carries only its reason, and then the numbers stay empty and the
     note says why. --}}
@php($calculated = $calculated ?? null)
@php($answer = $calculated !== null && ! isset($calculated['refused']) ? $calculated : null)
@php($said = $calculated === null ? null : (isset($calculated['refused']) ? __('sites.calculator.'.$calculated['refused']) : ($calculated['corrected'] ?? false ? __('sites.calculator.'.$calculated['reason'].'_corrected') : null)))
@php($money = fn ($sum) => number_format((float) $sum, 0, '', ' ').' '.__('sites.category.currency'))

@push('head')
    <script src="/js/calculator.js?v={{ filemtime(public_path('js/calculator.js')) }}" defer></script>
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
         data-text-return-before-pickup="{{ __('sites.calculator.return_before_pickup') }}"
         data-text-invalid="{{ __('sites.calculator.invalid') }}"
         data-text-failed="{{ __('sites.calculator.failed') }}">
    {{-- P-508: the header is a tinted strip of the card, the title centred with its subtitle under it. --}}
    <div class="calculator__head">
        <h2>{{ __('sites.calculator.title') }}</h2>
        <p class="calculator__subtitle">{{ __('sites.calculator.subtitle') }}</p>
    </div>
    {{-- P-624: a REAL form, and the two roads a page should have (ADR 0033). Without a script it is a plain
         GET to this very page, and the server prints the answer; `onsubmit="return false"` is itself a piece
         of JavaScript, so it cancels the journey only where there IS a script - and there the fetch of P-606
         does the work instead. The button is `submit` for the same reason: without a script it must press. --}}
    <form class="calculator__form" method="get" action="{{ $productUrl }}" onsubmit="return false">
        {{-- Two dates side by side on a wide screen, a column on a narrow one (both of the owner's mock-ups). --}}
        <div class="calculator__dates">
            {{-- P-629 (the owner, 06.11): the name stands IN the field while it is empty. The word is still
                 in the label, which is what names the input to a screen reader; only its picture moves. --}}
            <label><span class="sr-only">{{ __('sites.calculator.from') }}</span>
                <x-storefront.date-input name="from" :min="\App\Modules\Sites\Support\RentalDates::earliest()" :value="request()->query('from')" required :placeholder="__('sites.calculator.from')" />
            </label>
            <label><span class="sr-only">{{ __('sites.calculator.to') }}</span>
                <x-storefront.date-input name="to" :min="\App\Modules\Sites\Support\RentalDates::earliest()" :value="request()->query('to')" required :placeholder="__('sites.calculator.to')" />
            </label>
        </div>
        {{-- P-508: a stepper, and the field STAYS a number field - the buttons are an addition, never the only way in. --}}
        <label class="calculator__quantity">{{ __('sites.calculator.quantity') }}
            <span class="calculator__stepper">
                <button type="button" class="calculator__step" data-calculator-less aria-label="{{ __('sites.calculator.less') }}">&minus;</button>
                <input type="number" name="quantity" min="1" step="1" value="{{ (int) (request()->query('quantity') ?: 1) }}" required>
                <button type="button" class="calculator__step" data-calculator-more aria-label="{{ __('sites.calculator.more') }}">+</button>
            </span>
        </label>
        {{-- Pressed only where there is no script: with one, the fetch has already answered before a press. --}}
        <button type="submit" class="btn calculator__count">{{ __('sites.calculator.count') }}</button>
    </form>
    @if ($closedDates !== [])
        <p class="calculator__closed">{{ __('sites.calculator.closed') }} {{ implode(', ', array_map(fn (string $date) => date('d.m.Y', strtotime($date)), $closedDates)) }}</p>
    @endif
    {{-- P-624: the same node the script writes into. Without a script it carries what the SERVER said about
         the dates - that they were moved, or why they were refused - and with one it is empty until the
         first answer, exactly as before. --}}
    <p class="calculator__note{{ $said === null ? '' : ' is-info' }}" data-calculator-note{!! $said === null ? ' hidden' : '' !!}>{{ $said }}</p>
    {{-- P-508: the price is a tinted panel - the label, a big number, and a badge with the days that are billed.
         Nothing of the park is in it, by name or by badge (ADR 0010). --}}
    <div class="calculator__price" data-calculator-result{!! $answer === null ? ' hidden' : '' !!}>
        <p class="calculator__price-label">{{ __('sites.calculator.price') }}</p>
        <p class="calculator__price-sum"><strong data-calculator-total>{{ $answer === null ? '' : $money($answer['total']) }}</strong><span class="calculator__days" data-calculator-days>{{ $answer['days_text'] ?? '' }}</span></p>
        {{-- The owner's decision of 26.10: the per-unit line shows only when more than one thing is taken - at one it
             repeats the total, above one it is the only place the price of a single thing is visible. --}}
        <p class="calculator__unit" data-calculator-unit-row{!! $answer === null || (int) (request()->query('quantity') ?: 1) <= 1 ? ' hidden' : '' !!}>{{ __('sites.calculator.unit') }}: <span data-calculator-unit>{{ $answer === null ? '' : $money($answer['unit_price']) }}</span></p>
    </div>
    {{-- P-508: the deposit is printed ONCE on this page, here, and it stands before the calculator has answered -
         a constant line for one unit, which the script then updates for the chosen quantity. Before this card the
         same sentence stood twice: a line above the calculator (P-450) and a row inside its result. The words are
         the one component's (P-492), `script` mode: the sum and the parts carry the nodes the script writes into. --}}
    <x-storefront.deposit :sum="$answer['deposit'] ?? $depositSum" script class="calculator__deposit" />

    {{-- P-389: legacy's buyTitle and buy. Printed only for a product that has a used price; the script shows it when the answer says `offer`. Words about the price, none about the park (ADR 0010). --}}
    @if ($hasUsedPrice)
        <div class="calculator__offer" data-calculator-offer{!! ($answer['offer'] ?? false) ? '' : ' hidden' !!}>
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
        {{-- P-570: three cases. No entry - nothing is printed. Exactly one - shown as already chosen, its id in a
             hidden field, nothing to open: the visitor sees WHICH variant it is (a size, a colour) at once. Two or
             more - a choice, as before: the empty option makes the browser ask, and the server refuses the same way
             without a script (RentalVariants::needsChoice, CartController::add). --}}
        @php($variantChoices = $variantChoices ?? [])
        @if (count($variantChoices) === 1)
            <p class="calculator__variant" data-variant-chosen>{{ $variantChoices[0]['label'] }}</p>
            <input type="hidden" name="variant" value="{{ $variantChoices[0]['id'] }}">
        @elseif (count($variantChoices) > 1)
            <label class="calculator__variant">{{ __('sites.product.choose_variant') }}
                <select name="variant" required>
                    <option value="">{{ __('sites.product.choose_variant_empty') }}</option>
                    @foreach ($variantChoices as $choice)
                        <option value="{{ $choice['id'] }}">{{ $choice['label'] }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <button type="submit" class="btn calculator__submit">{{ __('sites.calculator.submit') }}</button>
    </form>
</section>
