{{--
    P-340, P-348: the storefront's date field. The twin of <x-admin.date-input>: a real native <input type="date">
    (the phone keeps its OS calendar), no Filament wrapper because the storefront does not load the admin CSS.
    The storefront loads no Alpine (ADR 0005, ADR 0033), so there is NO x-on:click here: it would never run, and
    App\Support\DateInput::OPEN_ON_CLICK is an Alpine expression over $el. The click-to-open rule lives in a
    plain listener in public/js/date-input.js that reacts to data-date-input. DateInputRuleTest guards both ends.

    P-629 (the owner, 06.11): an EMPTY field shows its own name - «Дата отримання» - and not the browser's
    format mask «дд.мм.рррр». A native date input has no placeholder, so the name is a span laid over the
    field and the field's own text is made transparent while it is empty; `date-input.js` marks the state
    with `data-empty`, because only the browser knows whether a value is there. Without the script the field
    is an ordinary date input with its mask, which is the shape it had before this - nothing is lost.

    :placeholder - the name to show while the field is empty. Omitted: no overlay, no wrapper behaviour.
--}}
@props(['placeholder' => null])
<span class="date-field"@if ($placeholder !== null) data-date-field @endif><input type="date" data-date-input {{ $attributes }}>@if ($placeholder !== null)<span class="date-field__label" aria-hidden="true">{{ $placeholder }}</span>@endif</span>
