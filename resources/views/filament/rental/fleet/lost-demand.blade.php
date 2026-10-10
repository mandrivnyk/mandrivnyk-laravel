{{--
    P-194: the list of purchases. Own markup only; the panel loads no Tailwind utilities (ADR 0019).
    Period selects by the day of the press. No comments inside HTML attributes.
--}}
@php($rows = $this->rows())
<x-filament-panels::page>
    <div style="font-size: 0.875rem; margin-bottom: 1rem;" data-lost="notice">
        Сюди потрапляє те, що менеджер сам записав кнопкою «Записати як втрачений попит» поруч із показаною на формі замовлення колізією. Показ сторінки нічого не пише. Одне натискання — один запис; нічого не згортається.
        «Бракувало до» — найбільша нестача, яку менеджер бачив на екрані, а не сума і не виміряна зайнятість: у «зайнято» входять і заявки. Для моделі без введеної місткості нестача невідома («невідомо»), але натискання рахується.
    </div>
    <form style="display: flex; gap: 1rem; margin-bottom: 1rem; align-items: end;">
        <label>З <input type="date" wire:model.live="from" data-lost="from"></label>
        <label>До <input type="date" wire:model.live="to" data-lost="to"></label>
    </form>
    @if ($rows === [])
        <div data-lost="empty">За цей період нічого не записано.</div>
    @else
        <table class="adm-cap-table" data-lost="table">
            <thead>
                <tr>
                    <th scope="col">Товар</th>
                    <th scope="col">Модель</th>
                    <th scope="col">Натискань</th>
                    <th scope="col">Бракувало до (показане), од.</th>
                    <th scope="col">Є в парку, од.</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr wire:key="lost-{{ $row['id'] }}" data-lost-row="{{ $row['id'] }}">
                        <td>{{ $row['legacy_id'] ?? '—' }}</td>
                        <th scope="row">{{ $row['name'] }}</th>
                        <td data-lost-times="{{ $row['id'] }}">{{ $row['times'] }}</td>
                        <td data-lost-short="{{ $row['id'] }}">{{ $row['shortfall'] ?? 'невідомо' }}</td>
                        <td>{{ $row['capacity'] ?? 'невідомо' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</x-filament-panels::page>
