{{--
    docs/tasks/P-145-bulk-capacity.md. One input per counted model without a capacity. The peak
    is shown beside the input and is never put in it. Empty input writes nothing; 0 is saved.
    Own stylesheet (adm-cap-, ADR 0019); the panel loads no Tailwind utilities. P-171: filled rows stay, the name and its input are tied by label for / aria-labelledby.
    No comments inside HTML attributes.
--}}
@php($rows = $this->rows())
@php($empty = count(array_filter($rows, fn ($r) => $r['capacity'] === null)))
<x-filament-panels::page>
    <div style="font-size: 0.875rem; margin-bottom: 1rem;" data-cap="notice">
        {{ __('Моделі без поштучного обліку й без одиниць: порожні — угорі, ті, де число вже введено, — нижче, з цим числом у полі, і його можна виправити. «В історії до» — найбільше, що було заброньовано одночасно: це підказка «щонайменше стільки колись було», а не наявність, і в поле вона не підставляється. Порожнє поле нічого не пише й не стирає збереженого: воно означає «невідомо». Нуль — окреме твердження «жодної штуки», і він зберігається. Спосіб обліку тут не міняється: це робиться на картці товару.') }}
    </div>
    @if ($rows === [])
        <div data-cap="empty">{{ __('Моделей без поштучного обліку немає.') }}</div>
    @else
        <div data-cap="count" style="margin-bottom: 0.5rem;">{{ __('Моделей без місткості:') }} <strong>{{ $empty }}</strong> {{ __('з :v1', ['v1' => count($rows)]) }}</div>
        <form wire:submit="save">
            <table class="adm-cap-table" data-cap="table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('Товар') }}</th>
                        <th scope="col">{{ __('Модель') }}</th>
                        <th scope="col">{{ __('Скільки є, од.') }}</th>
                        <th scope="col">{{ __('В історії до, од.') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr wire:key="cap-{{ $row['id'] }}" data-cap-row="{{ $row['id'] }}">
                            <td>{{ $row['legacy_id'] ?? '—' }}</td>
                            <th scope="row" class="adm-cap-name" id="cap-name-{{ $row['id'] }}"><label for="cap-input-{{ $row['id'] }}">{{ $row['name'] }}</label></th>
                            <td class="adm-cap-input">
                                <x-filament::input.wrapper>
                                    <x-filament::input id="cap-input-{{ $row['id'] }}" type="number" min="0" step="1" placeholder="{{ __('невідомо') }}" aria-labelledby="cap-name-{{ $row['id'] }}" :value="$row['capacity']" wire:model="values.{{ $row['id'] }}" />
                                </x-filament::input.wrapper>
                            </td>
                            <td class="adm-cap-peak" data-cap-peak="{{ $row['id'] }}">{{ $row['peak'] ?? __('немає') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div style="margin-top: 1rem;">
                <x-filament::button type="submit">{{ __('Зберегти введене') }}</x-filament::button>
            </div>
        </form>
    @endif
</x-filament-panels::page>
