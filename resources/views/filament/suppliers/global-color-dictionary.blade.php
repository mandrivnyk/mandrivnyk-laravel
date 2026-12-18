{{--
    P-520: the legacy's `globalRulesModalHtml()` - the colour synonyms that apply to every supplier, always.
    Read-only: in the legacy it is a code constant, not something a person edits.
--}}
<div class="supplier-color-dictionary">
    <p><em>{{ __('діє для всіх постачальників завжди') }}</em></p>
    <p>{{ __('Ці синоніми застосовуються завжди, до будь-яких профільних чи побрендових «Синонімів кольорів». Записи профілю/бренду лише') }} <strong>{{ __('доповнюють') }}</strong> {{ __('цей список — той самий ключ у профілі глобальний не перекриває.') }}</p>
    @foreach ($aliases as $alias => $color)
        <div><span>{{ $alias }}</span> <span>{{ $color }}</span></div>
    @endforeach
    <p>{{ __('Режим сторони L/R за замовчуванням (якщо профіль його не перевизначає):') }} <strong>{{ $defaultSide }}</strong></p>
</div>
