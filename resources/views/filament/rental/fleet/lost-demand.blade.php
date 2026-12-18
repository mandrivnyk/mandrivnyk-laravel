{{--
    P-194: the list of purchases. Own markup only; the panel loads no Tailwind utilities (ADR 0019).
    Period selects by the day of the press. No comments inside HTML attributes.
--}}
@php($rows = $this->rows())
<x-filament-panels::page>
    <div style="font-size: 0.875rem; margin-bottom: 1rem;" data-lost="notice">
        {{ __('Сюди потрапляє те, що менеджер сам записав кнопкою «Записати як втрачений попит» поруч із показаною на формі замовлення колізією. Показ сторінки нічого не пише. Одне натискання — один запис; нічого не згортається. «Бракувало до» — найбільша нестача, яку менеджер бачив на екрані, а не сума і не виміряна зайнятість: у «зайнято» входять і заявки. Якщо нестача не виміряна («не виміряно» — місткість не введена або показане не дало нестачі), менеджер усе одно сказав, що бракувало: такий рядок не нуль, і в переліку він рахується як нестача в одну одиницю. Порядок: найбільша виміряна нестача зверху, потім за кількістю разів, далі за номером.') }}
    </div>
    <form style="display: flex; gap: 1rem; margin-bottom: 1rem; align-items: end;">
        <label>{{ __('З') }} <x-admin.date-input wire:model.live="from" data-lost="from" /></label>
        <label>{{ __('До') }} <x-admin.date-input wire:model.live="to" data-lost="to" /></label>
    </form>
    @if ($rows === [])
        <div data-lost="empty">{{ __('За цей період нічого не записано.') }}</div>
    @else
        <table class="adm-cap-table adm-rows" data-lost="table">
            <thead>
                <tr>
                    <th scope="col">{{ __('Товар') }}</th>
                    <th scope="col">{{ __('Модель') }}</th>
                    <th scope="col">{{ __('Разів сказали «бракувало»') }}</th>
                    <th scope="col">{{ __('Бракувало до (показане), од.') }}</th>
                    <th scope="col">{{ __('Є в парку, од.') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr wire:key="lost-{{ $row['id'] }}" data-lost-row="{{ $row['id'] }}">
                        <td>{{ $row['legacy_id'] ?? '—' }}</td>
                        <th scope="row">{{ $row['name'] }}</th>
                        <td data-lost-times="{{ $row['id'] }}">{{ $row['times'] }}</td>
                        <td data-lost-short="{{ $row['id'] }}">{{ $row['measured'] ? $row['shortfall'] : __('не виміряно') }}</td>
                        <td>{{ $row['capacity'] ?? __('невідомо') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</x-filament-panels::page>
