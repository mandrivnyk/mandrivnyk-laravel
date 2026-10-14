{{--
    P-280: the only place in the views where a date input is written (DateInputRuleTest guards that).
    The click handler is the panel-wide rule, App\Support\Admin\DateInput; wire:model, aria-label and
    data-* arrive through the attributes. The `class` lands on the wrapper, so a screen can size it.
--}}
<x-filament::input.wrapper :attributes="$attributes->only('class')">
    <x-filament::input type="date" :attributes="$attributes->except('class')->merge(\App\Support\Admin\DateInput::attributes())" />
</x-filament::input.wrapper>
