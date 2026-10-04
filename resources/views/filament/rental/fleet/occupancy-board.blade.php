{{--
    docs/tasks/P-102-occupancy-board.md. Read-only: nothing here posts, and no cell is an error.
    A cell with more taken than there are units is shown plainly and opened to see which
    bookings make it up (ADR 0010: the system shows, the manager decides). An unknown number
    of units is an empty denominator, never 0. No comments inside HTML attributes, and no
    Tailwind utilities: the panel loads only `occ-` rules from resources/css/filament/rental/occupancy-board.css.
--}}
@php
    use App\Modules\Rental\Filament\Pages\OccupancyBoard as B;
    $dates = $this->dates();
    $rows = $this->rows();
    $open = $this->openCell();
    $weekdays = ['нд', 'пн', 'вт', 'ср', 'чт', 'пт', 'сб'];
@endphp

<x-filament-panels::page>
    <div class="occ-notice" data-occ="not-shown">{{ B::NOT_SHOWN }}</div>
    <div class="occ-notice">
        Рахуються всі бронювання, крім скасованих, зокрема повернені: усі 3 788 перенесених мають статус «повернено» (виміряно 2026-10-04).
        Знаменник — одиниці моделі з парку, крім списаних. Порожній знаменник означає, що одиниць цієї моделі ще не заведено, а не що їх нуль.
        Клітинка з рамкою — зайнято більше, ніж є одиниць: це не помилка даних, менеджер вирішує; натисніть на неї, щоб побачити бронювання.
    </div>

    <div class="occ-filters">
        <label>З дати <input type="date" wire:model.live="from" value="{{ $this->windowStart()->toDateString() }}"></label>
        <label>Днів
            <select wire:model.live="days">
                @foreach ([7, 14, 31, 62] as $n)
                    <option value="{{ $n }}">{{ $n }}</option>
                @endforeach
            </select>
        </label>
        <label class="occ-check"><input type="checkbox" wire:model.live="busy"> лише моделі із зайнятістю в цьому періоді</label>
        <a class="occ-link" href="{{ $this->shiftUrl(-$this->windowDays()) }}">&larr; раніше</a>
        <a class="occ-link" href="{{ B::getUrl() }}">сьогодні</a>
        <a class="occ-link" href="{{ $this->shiftUrl($this->windowDays()) }}">пізніше &rarr;</a>
    </div>

    @if ($open !== null)
        <div class="occ-detail" data-occ="detail">
            <p class="occ-detail-title">
                {{ $open['name'] }}, {{ $open['date']->format('d.m.Y') }}:
                зайнято {{ $open['bookings']->sum('quantity') }} з <span data-denominator="{{ $open['units'] }}">{{ $open['units'] }}</span>
                @if ($open['units'] === null) <em>(одиниць не заведено)</em> @endif
            </p>
            <table class="occ-detail-table">
                <thead><tr><th>Бронь</th><th>Замовлення</th><th>Кількість</th><th>Період</th><th>Статус</th><th>Видані одиниці</th></tr></thead>
                <tbody>
                    @foreach ($open['bookings'] as $b)
                        <tr>
                            <td>#{{ $b->id }}</td>
                            <td>{{ $b->order_id }} ({{ B::orderNumber($b->order_number) }})</td>
                            <td>{{ $b->quantity }}</td>
                            <td>{{ \Carbon\Carbon::parse($b->date_from)->format('d.m.Y') }} – {{ \Carbon\Carbon::parse($b->date_to)->format('d.m.Y') }}</td>
                            <td>{{ $b->status->value }}</td>
                            <td data-occ="detail-units">{{ implode(', ', \App\Modules\Rental\Availability\OccupancyGrid::unitNames($b->unit_names)) ?: 'ще не видано' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <button type="button" class="occ-link" wire:click="close">закрити</button>
        </div>
    @endif

    <div class="occ-scroll">
        <table class="occ-board">
            <thead>
                <tr>
                    <th class="occ-model">Модель</th>
                    <th class="occ-units">Одиниць</th>
                    @foreach ($dates as $d)
                        <th class="occ-day">{{ $d->format('d.m') }}<br>{{ $weekdays[$d->dayOfWeek] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <th class="occ-model">{{ $row['name'] }}</th>
                        <td class="occ-units" data-units="{{ $row['units'] }}">{{ $row['units'] }}</td>
                        @foreach ($dates as $d)
                            @php $cell = $row['cells'][$d->toDateString()]; @endphp
                            @if ($cell['load'] > 0)
                                <td class="occ-cell @if ($cell['over']) occ-over @endif" data-over="{{ $cell['over'] ? 1 : 0 }}">
                                    <button type="button" class="occ-btn" wire:click="select({{ $row['product_id'] }}, '{{ $d->toDateString() }}')" title="Брони: {{ implode(', ', $cell['booking_ids']) }}"><span class="occ-load">{{ $cell['load'] }}</span>/<span class="occ-den" data-denominator="{{ $row['units'] }}">{{ $row['units'] }}</span></button>
                                    @if ($cell['unit_names'] !== [])
                                        <span class="occ-names" data-occ="unit-names">{{ implode(', ', $cell['unit_names']) }}</span>
                                    @endif
                                </td>
                            @else
                                <td class="occ-cell"></td>
                            @endif
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="{{ count($dates) + 2 }}">Моделей, що мають бронювання або одиниці, немає.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-filament-panels::page>
