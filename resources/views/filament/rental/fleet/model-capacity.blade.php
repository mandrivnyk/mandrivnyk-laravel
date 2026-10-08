{{--
    docs/tasks/P-145-bulk-capacity.md. One input per counted model without a capacity. The peak
    is shown beside the input and is never put in it. Empty input writes nothing; 0 is saved.
    Filament components and inline styles only: the panel loads no Tailwind utilities.
    No comments inside HTML attributes.
--}}
@php($rows = $this->rows())
<x-filament-panels::page>
    <div style="font-size: 0.875rem; margin-bottom: 1rem;" data-cap="notice">
        Моделі без поштучного обліку, у яких ще немає ні одиниць, ні введеної місткості. Введіть, скільки їх є, і збережіть усе одним натисканням.
        «В історії до» — найбільше, що було заброньовано одночасно: це підказка «щонайменше стільки колись було», а не наявність, і в поле вона не підставляється.
        Порожнє поле нічого не пише: воно означає «невідомо». Нуль — окреме твердження «жодної штуки», і він зберігається. Спосіб обліку тут не міняється: це робиться на картці товару.
    </div>
    @if ($rows === [])
        <div data-cap="empty">Моделей, яким бракує місткості, немає.</div>
    @else
        <div data-cap="count" style="margin-bottom: 0.5rem;">Моделей без місткості: <strong>{{ count($rows) }}</strong></div>
        <form wire:submit="save">
            <table style="width: 100%; border-collapse: collapse;" data-cap="table">
                <thead>
                    <tr style="text-align: left;">
                        <th style="padding: 0.25rem 0.5rem;">Товар</th>
                        <th style="padding: 0.25rem 0.5rem;">Модель</th>
                        <th style="padding: 0.25rem 0.5rem;">В історії до, од.</th>
                        <th style="padding: 0.25rem 0.5rem; width: 12rem;">Скільки є, од.</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr wire:key="cap-{{ $row['id'] }}" data-cap-row="{{ $row['id'] }}">
                            <td style="padding: 0.25rem 0.5rem;">{{ $row['legacy_id'] ?? '—' }}</td>
                            <td style="padding: 0.25rem 0.5rem;">{{ $row['name'] }}</td>
                            <td style="padding: 0.25rem 0.5rem;" data-cap-peak="{{ $row['id'] }}">{{ $row['peak'] ?? 'немає' }}</td>
                            <td style="padding: 0.25rem 0.5rem;">
                                <x-filament::input.wrapper>
                                    <x-filament::input type="number" min="0" step="1" placeholder="невідомо" wire:model="values.{{ $row['id'] }}" />
                                </x-filament::input.wrapper>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div style="margin-top: 1rem;">
                <x-filament::button type="submit">Зберегти введене</x-filament::button>
            </div>
        </form>
    @endif
</x-filament-panels::page>
