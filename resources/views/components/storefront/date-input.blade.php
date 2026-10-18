{{--
    P-340: the storefront's date field. The twin of <x-admin.date-input>: a real native <input type="date">
    (the phone keeps its OS calendar) carrying the SAME click-to-open rule, App\Support\Admin\DateInput
    (a constant, not CSS: the storefront does not load the admin stylesheet, so no Filament wrapper here).
    The storefront does not load Alpine, so the x-on:click attribute is the rule's declaration and
    data-date-input is what public/js/calculator.js listens to. DateInputRuleTest renders both components.
--}}
<input type="date" data-date-input {{ $attributes->merge(\App\Support\Admin\DateInput::attributes()) }}>
