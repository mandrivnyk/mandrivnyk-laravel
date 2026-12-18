{{--
    docs/tasks/P-300-two-thousand-values-that-nobody-can-see.md, ADR 0022, ADR 0029:
    read-only "Характеристики" block of the catalogue product's card. `$block` is
    built by App\Modules\Rental\Catalogue\AttributesBlockPresenter::build(). It
    reuses the variants block's own CSS classes (already registered, already
    with a dark side); no form field lives here, so saving the product never
    writes a characteristic.
--}}
<div class="fi-rental-catalogue-variants">
    <p class="fi-rental-catalogue-variants__price-note">
        @if ($block['hasType'])
            {{ __('Тип товару:') }} <strong>{{ $block['typeName'] }}</strong>{{ __('. У типу :v1', ['v1' => $block['typeAttributes']]) }} {{ $block['typeAttributes'] === 1 ? __('характеристика') : __('характеристик') }}{{ __('; не заповнено: :v1.', ['v1' => $block['unfilled']]) }}
        @else
            {{ __('Тип товару не вказано, тож набір характеристик невідомий.') }}
        @endif
    </p>

    @if (count($block['rows']) === 0)
        <p class="fi-rental-catalogue-variants__empty">
            {{ __('У цього товару немає жодного значення характеристики.') }}
        </p>
    @else
        <table class="fi-rental-catalogue-variants__table adm-rows">
            <thead>
                <tr>
                    <th>{{ __('Характеристика') }}</th>
                    <th>{{ __('Значення') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($block['rows'] as $row)
                    <tr data-attribute-row>
                        <td class="fi-rental-catalogue-variants__cell--name">
                            {{ $row['name'] }}
                            @if ($row['outsideType'])
                                <span class="fi-rental-catalogue-variants__badge fi-rental-catalogue-variants__badge--unavailable">{{ __('поза набором типу') }}</span>
                            @endif
                        </td>
                        <td>
                            @foreach ($row['entries'] as $entry)
                                <div data-attribute-value>
                                    {{ $entry['text'] }}
                                    @if ($entry['variant'] !== null)
                                        <span class="fi-rental-catalogue-variants__badge fi-rental-catalogue-variants__badge--manual" data-variant-value>{{ __('лише варіант: :v1', ['v1' => $entry['variant']]) }}</span>
                                    @endif
                                </div>
                            @endforeach
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="fi-rental-catalogue-variants__readonly-note">
        <p class="fi-rental-catalogue-variants__readonly-note-title">{{ __('Чому характеристики тут не редагуються') }}</p>
        <p>
            {{ __('Це копія зі старої адмінки, яка поки лишається системою обліку: прокат досі працює на ній. Наступний імпорт звіряє значення зі старою базою (updateOrCreate) і видаляє ті, яких там немає, тож правка тут зникла б при наступному імпорті. Щоб змінити значення, відкрийте цей товар у старій адмінці (Webasyst) прокату: нове значення приїде сюди наступним імпортом.') }}
        </p>
    </div>
</div>
