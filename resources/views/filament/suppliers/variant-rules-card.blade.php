{{--
    P-520: the legacy's `variantRulesCardHtml()` - the SAVED state of a profile's variant-name rules (brands,
    general rules, per-brand overrides) in a form readable at a glance. It shows what is in the database, not
    what is typed into the fields below. Plain markup: the panel loads only its own compiled CSS, so a utility
    class here would silently do nothing (ADR 0019).
--}}
<div class="supplier-rulecard">
    <p>
        <strong>{{ $name }}</strong>
        <span>{{ $code }}</span>
        @if (count($brands))
            <span> · {{ count($brands) }} {{ $brandsWord }}</span>
        @endif
    </p>

    <h4>{{ __('Бренди профілю') }}</h4>
    @if (count($brands))
        <ul>
            @foreach ($brands as $brand)
                <li>{{ $brand }}</li>
            @endforeach
        </ul>
    @else
        <p><em>{{ __('брендів не додано') }}</em></p>
    @endif

    <h4>{{ __('Загальні правила профілю') }}</h4>
    <p>{{ __('Синоніми кольорів:') }} @if ($aliases !== '') {{ $aliases }} @else <em>{{ __('не задано') }}</em> @endif</p>
    <p>{{ __('Режим сторони L/R:') }} <strong>{{ $sideLabel }}</strong></p>

    <h4>{{ __('Перевизначення по бренду') }}</h4>
    @if (count($overrides))
        <ul>
            @foreach ($overrides as $override)
                <li>{{ $override['brand'] }}: {{ $override['side'] }}@if ($override['aliases'] !== '') · {{ $override['aliases'] }}@endif</li>
            @endforeach
        </ul>
    @else
        <p><em>{{ __('перевизначень по бренду немає') }}</em></p>
    @endif
</div>
