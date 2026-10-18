{{--
    P-340, P-348: the storefront's date field. The twin of <x-admin.date-input>: a real native <input type="date">
    (the phone keeps its OS calendar), no Filament wrapper because the storefront does not load the admin CSS.
    The storefront loads no Alpine (ADR 0005, ADR 0033), so there is NO x-on:click here: it would never run, and
    App\Support\DateInput::OPEN_ON_CLICK is an Alpine expression over $el. The click-to-open rule lives in a
    plain listener in public/js/calculator.js that reacts to data-date-input. DateInputRuleTest guards both ends.
--}}
<input type="date" data-date-input {{ $attributes }}>
