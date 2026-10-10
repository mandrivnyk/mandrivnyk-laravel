{{--
    docs/tasks/P-105-board-as-the-sheet.md. Read-only: nothing here posts, and no cell is an error.
    A column is one unit, a row is one day. The lane "не призначено" of each model shows the
    bookings that have no unit yet. A day with more taken than there are units is outlined in
    the lane and opened to see which bookings make it up (ADR 0010: the system shows, the manager
    decides). No comments inside HTML attributes, and no Tailwind utilities: the panel loads only
    `occ-` rules from resources/css/filament/rental/occupancy-board.css.
--}}
@php
    use App\Modules\Rental\Enums\BoardMarkKind as K;
    use App\Modules\Rental\Filament\Pages\OccupancyBoard as B;
    use App\Modules\Orders\Filament\OrderCardPresenter as P;
    $marks = app(\App\Modules\Rental\Fleet\BoardMarks::class);
    $mStart = $marks->mark(K::Start);
    $mEnd = $marks->mark(K::End);
    $mVerbal = $marks->mark(K::Verbal);
    $mPinned = $marks->mark(K::Pinned);
    $grid = $this->grid();
    $dates = $grid['dates'];
    $month = $this->monthStart();
    $open = $this->openCell();
    $weekdays = ['нд', 'пн', 'вт', 'ср', 'чт', 'пт', 'сб'];
    $months = [1 => 'січень', 'лютий', 'березень', 'квітень', 'травень', 'червень', 'липень', 'серпень', 'вересень', 'жовтень', 'листопад', 'грудень'];
    $weekend = fn (string $date): bool => in_array(\Carbon\Carbon::parse($date)->dayOfWeek, [0, 6], true);
@endphp

<x-filament-panels::page>
    {{-- P-156: the two caveats are folded by default, but the folded line says in words what is folded (P-102: the board must not look complete). --}}
    @php $notesOpen = $this->notesOpen(); @endphp
    <div class="occ-notes" data-occ="notes" data-open="{{ $notesOpen ? 1 : 0 }}">
        <button type="button" class="occ-notes-toggle" data-occ="notes-toggle" aria-expanded="{{ $notesOpen ? 'true' : 'false' }}" wire:click="toggleNotes">
            <span class="occ-notes-caret">{{ $notesOpen ? '▾' : '▸' }}</span>
            <strong>Чого дошка не показує і як її читати</strong>
            <span class="occ-notes-hint">{{ B::NOT_SHOWN_HINT }}</span>
            <span class="occ-notes-act">{{ $notesOpen ? 'згорнути' : 'розгорнути' }}</span>
        </button>
        @if ($notesOpen)
            <div class="occ-notice" data-occ="not-shown">{{ B::NOT_SHOWN }}</div>
            <div class="occ-notice" data-occ="how-to-read">
                Рахуються всі бронювання, крім скасованих, зокрема повернені: усі 3 788 перенесених мають статус «повернено» (виміряно 2026-10-04).
                Бронювання стоїть у стовпці речі, коли ту річ видано під нього або закріплено за ним наперед (закріплене — пунктирне, з позначкою {{ $mPinned }}); решта — у смузі «не призначено», бо бронь на моделі, а річ призначається при видачі (ADR 0011).
                Стан одиниці (чистка, ремонт тощо) не має власних дат: його зафарбовано від дня останньої події, що привела одиницю до цього стану, а без події — від сьогодні й до кінця місяця.
                Річ у дорозі Новою Поштою (ВІДПР — до клієнта, НАЗАД — від клієнта) зафарбована від дня відправлення до дня, коли хтось підтвердив прибуття; смугаста — прибуття ще не підтверджене, і строку у дороги нема. Бронювання, що вже займає день, лишає клітинку собі, а дорогу називає в підказці.
                Списана одиниця лишається стовпцем, приглушеним. «Одиниць» — одиниці моделі, крім списаних, або число, введене для моделі без поштучного обліку (у підказці стовпця — «число»); «невідомо» означає, що кількості ще нема, а не що її нуль. Модель без поштучного обліку має безіменні місця (·): за кожним місцем немає речі, і стан чи ремонт на ньому не записати.
                Вихідні (сб, нд) виділені. Клітинка смуги «не призначено» з рамкою — зайнято більше, ніж є одиниць: це не помилка даних, менеджер вирішує; натисніть на клітинку, щоб побачити бронювання.
            </div>
        @endif
    </div>
    @if (! $grid['has_units'])
        <div class="occ-notice occ-notice-warn" data-occ="no-units">{{ B::NO_UNITS }}</div>
    @endif
    <div class="occ-legend" data-occ="legend">
        @foreach (K::cases() as $kind)
            <span class="occ-mark" data-occ="legend-{{ $kind->value }}">{{ $marks->mark($kind) }}</span> {{ $marks->meaning($kind) }}
        @endforeach
    </div>

    @if ($grid['tabs'] === [])
        <div class="occ-notice occ-notice-warn" data-occ="no-tabs">{{ B::NO_TABS }}</div>
    @else
        <div class="occ-tabs" data-occ="tabs">
            @foreach ($grid['tabs'] as $tab)
                <button type="button" class="occ-tab @if ($tab['key'] === $grid['tab']) occ-tab-on @endif" data-occ="tab" data-tab="{{ $tab['key'] }}" wire:click="openTab('{{ $tab['key'] }}')">{{ $tab['name'] }}</button>
            @endforeach
        </div>
    @endif

    <div class="occ-filters">
        <label>Місяць <input type="month" data-occ="month-input" value="{{ $month->format('Y-m') }}" wire:change="$set('month', $event.target.value)"></label>
        <label class="occ-check"><input type="checkbox" wire:model.live="busy"> лише моделі, де в цьому місяці щось відбувається</label>
        <a class="occ-link" href="{{ $this->monthUrl(-1) }}">&larr; раніше</a>
        <a class="occ-link" href="{{ $this->monthUrl(null) }}">сьогодні</a>
        <a class="occ-link" href="{{ $this->monthUrl(1) }}">пізніше &rarr;</a>
        <strong class="occ-month" data-occ="month">{{ $months[$month->month] }} {{ $month->year }}</strong>
    </div>

    @if ($grid['categories'] !== [])
        <div class="occ-cats" data-occ="categories">
            <span class="occ-cats-label">Категорія</span>
            <button type="button" class="occ-cat-btn @if ($this->categories === []) occ-cat-on @endif" data-occ="cat-all" wire:click="$set('categories', [])">Усі</button>
            @foreach ($grid['categories'] as $id => $cat)
                <button type="button" class="occ-cat-btn @if (in_array((string) $id, $this->categories, true)) occ-cat-on @endif" data-occ="cat" data-id="{{ $id }}" style="--occ-depth: {{ $cat['depth'] }}" wire:click="toggleCategory('{{ $id }}')">{{ $cat['name'] }}</button>
            @endforeach
        </div>
    @endif

    {{--
        P-177: the panel replaces the table that used to stand above the board. It is fixed to the right edge,
        so it lies over the page and the grid underneath is neither pushed nor rebuilt. One panel: the order
        and the client of each booking of the open cell, with a real link to the order.
    --}}
    @if ($open !== null)
        <aside class="occ-panel" data-occ="detail">
            <div class="occ-panel-head">
                <p class="occ-detail-title">
                    {{ $open['name'] }}, {{ $open['date']->format('d.m.Y') }}:
                    зайнято {{ $open['bookings']->sum('quantity') }} з <span data-denominator="{{ $open['units'] }}">{{ $open['units'] }}</span>
                    @if ($open['units'] === null) <em>(кількість невідома)</em> @endif
                </p>
                <button type="button" class="occ-link" data-occ="detail-close" wire:click="close">закрити</button>
            </div>
            @foreach ($open['bookings'] as $b)
                <section class="occ-panel-booking" data-occ="detail-booking" data-booking-card="{{ $b->id }}">
                    @if ($b->order_id !== null)
                        <a class="occ-link occ-panel-order" data-occ="order-link" href="{{ B::orderUrl((int) $b->order_id) }}">Відкрити замовлення {{ B::orderNumber($b->order_number) }}</a>
                    @else
                        <span class="occ-panel-order">Замовлення не вказано</span>
                    @endif
                    <dl class="occ-panel-facts">
                        <div><dt>Клієнт</dt><dd data-occ="detail-client">{{ $b->client_name ?: '—' }}</dd></div>
                        <div><dt>Телефон</dt><dd data-occ="detail-phone">{{ P::shortPhone($b->client_phone) ?: '—' }}</dd></div>
                        <div><dt>Стан замовлення</dt><dd>{{ P::statusLabel(\App\Modules\Orders\Enums\OrderStatus::tryFrom((string) $b->order_status)) }}</dd></div>
                        <div><dt>Канал</dt><dd>{{ P::channelLabel(\App\Modules\Orders\Enums\OrderChannel::tryFrom((string) $b->order_channel)) }}</dd></div>
                        <div><dt>Разом</dt><dd>{{ P::money($b->order_total) ?? '—' }}</dd></div>
                        <div><dt>Бронь</dt><dd>#{{ $b->id }}, {{ $b->status->value }}</dd></div>
                        <div><dt>Кількість</dt><dd>{{ $b->quantity }}</dd></div>
                        <div><dt>Період</dt><dd>{{ \Carbon\Carbon::parse($b->date_from)->format('d.m.Y') }} – {{ \Carbon\Carbon::parse($b->date_to)->format('d.m.Y') }}</dd></div>
                        <div><dt>Видані одиниці</dt><dd data-occ="detail-units">{{ implode(', ', \App\Modules\Rental\Availability\OccupancyGrid::unitNames($b->unit_names)) ?: 'ще не видано' }}</dd></div>
                        <div><dt>Закріплені одиниці</dt><dd data-occ="detail-pinned">{{ implode(', ', \App\Modules\Rental\Availability\OccupancyGrid::unitNames($b->pinned_names)) ?: '—' }}</dd></div>
                    </dl>
                </section>
            @endforeach
        </aside>
    @endif

    {{--
        P-177: the hover card. A cell names the bookings it is made of (data-tip); the card is cut from the hidden
        sources below by this component and drawn outside the scroll box with position: fixed, so the edge of the
        scroll does not clip it. The link in it is a real href (middle button and Ctrl-click open the order); a plain
        click is taken over to open the panel on the right instead. No comments inside the attribute.
    --}}
    <div class="occ-root" x-data="{ shown: false, pos: '', product: 0, date: '', timer: null, cancel() { clearTimeout(this.timer); }, leave() { this.cancel(); this.timer = setTimeout(() => { this.shown = false; }, 250); }, over(e) { const el = e.target.closest('[data-tip]'); if (! el) { return; } this.cancel(); this.show(el); }, show(el) { const box = this.$refs.tip; const ids = el.dataset.tip.split(',').filter(Boolean); const sources = [...this.$root.querySelectorAll('[data-tip-src]')]; box.replaceChildren(); ids.slice(0, 5).forEach((id) => { const src = sources.find((n) => n.dataset.tipSrc === id); if (src) { box.appendChild(src.cloneNode(true)); } }); if (ids.length > 5) { const more = document.createElement('div'); more.textContent = 'ще ' + (ids.length - 5); box.appendChild(more); } const unit = document.createElement('div'); unit.className = 'occ-tip-unit'; unit.textContent = el.dataset.tipUnit + (el.dataset.tipNote ? ' (' + el.dataset.tipNote + ')' : ''); box.appendChild(unit); box.dataset.many = ids.length > 1 ? '1' : '0'; this.product = Number(el.dataset.product); this.date = el.dataset.date; this.shown = true; this.$nextTick(() => { const r = el.getBoundingClientRect(); const b = box.getBoundingClientRect(); let left = r.right + 6; if (left + b.width > window.innerWidth - 8) { left = Math.max(8, r.left - b.width - 6); } const top = Math.max(8, Math.min(r.top, window.innerHeight - b.height - 8)); this.pos = 'left:' + left + 'px;top:' + top + 'px'; }); }, open(e) { const a = e.target.closest('[data-occ-open]'); if (! a || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey) { return; } e.preventDefault(); this.shown = false; this.$wire.select(this.product, this.date); } }">
    <div class="occ-tip" data-occ="tip" x-ref="tip" x-show="shown" x-cloak :style="pos" wire:ignore @mouseenter="cancel()" @mouseleave="leave()" @click="open($event)"></div>
    <div hidden data-occ="tip-sources">
        @foreach ($grid['groups'] as $g)
            @foreach ($g['models'] as $m)
                @foreach ($m['booking_facts'] as $bid => $f)
                    <div class="occ-tip-row" data-tip-src="{{ $bid }}">
                        @if ($f['order_id'] !== null)
                            <a class="occ-tip-link" data-occ-open href="{{ B::orderUrl($f['order_id']) }}">Замовлення {{ B::orderNumber($f['order_number']) }}</a>
                        @else
                            <span class="occ-tip-link">Замовлення не вказано</span>
                        @endif
                        <span class="occ-tip-client">{{ $f['client'] ?: 'клієнт не вказаний' }}</span>
                        <span class="occ-tip-dates">{{ \Carbon\Carbon::parse($f['from'])->format('d.m') }} – {{ \Carbon\Carbon::parse($f['to'])->format('d.m') }}</span>
                        <span class="occ-tip-status">{{ $f['status'] }}</span>
                        <span class="occ-tip-qty">{{ $f['quantity'] }} шт</span>
                    </div>
                @endforeach
            @endforeach
        @endforeach
    </div>
    <div class="occ-scroll" @mouseover="over($event)" @mouseout="leave()" @scroll.passive="shown = false">
        <table class="occ-board">
            <thead>
                <tr class="occ-h1">
                    <th class="occ-date occ-corner" rowspan="4">День</th>
                    @foreach ($grid['groups'] as $group)
                        <th class="occ-band" colspan="{{ collect($group['models'])->sum(fn ($m) => count($m['columns']) + 1) }}" data-occ="band">{{ $group['name'] }}</th>
                    @endforeach
                </tr>
                <tr class="occ-h2">
                    @foreach ($grid['groups'] as $group)
                        @foreach ($group['models'] as $m)
                            <th class="occ-model" colspan="{{ count($m['columns']) + 1 }}" title="{{ $m['name'] }}" data-short="{{ $m['short_name'] === null ? 0 : 1 }}">{{ $m['short_name'] ?? $m['name'] }}</th>
                        @endforeach
                    @endforeach
                </tr>
                <tr class="occ-h3">
                    @foreach ($grid['groups'] as $group)
                        @foreach ($group['models'] as $m)
                            <th class="occ-qty" colspan="{{ count($m['columns']) + 1 }}" data-units="{{ $m['units'] }}" data-mode="{{ $m['mode'] }}" title="{{ $m['mode'] === 'counted' ? 'Число, введене для моделі без поштучного обліку' : 'Одиниці моделі, крім списаних' }}">Одиниць: {{ $m['units'] ?? 'невідомо' }}</th>
                        @endforeach
                    @endforeach
                </tr>
                <tr class="occ-h4">
                    @foreach ($grid['groups'] as $group)
                        @foreach ($group['models'] as $m)
                            @foreach ($m['columns'] as $col)
                                @if ($col['named'])
                                    <th class="occ-unit @if ($col['muted']) occ-muted @endif" data-unit-status="{{ $col['status'] }}" title="{{ $col['reason'] ?? $col['inventory_no'] }}"><span class="occ-vt">{{ $col['inventory_no'] }}</span></th>
                                @else
                                    <th class="occ-unit occ-seat" data-occ="seat" title="{{ $col['reason'] }}"><span class="occ-vt">&middot;</span></th>
                                @endif
                            @endforeach
                            <th class="occ-unit occ-lane-head" data-occ="lane-head" title="{{ $m['lane_title'] }}"><span class="occ-vt">{{ $m['lane_label'] }}</span></th>
                        @endforeach
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @if ($grid['groups'] !== [])
                        @foreach ($dates as $date)
                            @php $wk = $weekend($date); $dt = \Carbon\Carbon::parse($date); @endphp
                            <tr data-date="{{ $date }}">
                                <th class="occ-date @if ($wk) occ-wk @endif" data-weekend="{{ $wk ? 1 : 0 }}">{{ $dt->format('d.m') }} {{ $weekdays[$dt->dayOfWeek] }}</th>
                                @foreach ($grid['groups'] as $g)
                                    @foreach ($g['models'] as $m)
                                        @foreach ($m['columns'] as $col)
                                            @php $c = $col['cells'][$date] ?? null; $base = 'occ-cell'.($wk ? ' occ-wk' : '').($col['muted'] ? ' occ-muted' : ''); @endphp
                                            @if ($c === null)
                                                <td class="{{ $base }}"></td>
                                            @elseif ($c['kind'] === 'booking')
                                                <td class="{{ $base }} occ-bk occ-c{{ $c['colour'] }} @if ($c['verbal']) occ-verbal @endif @if ($c['start']) occ-start @endif @if ($c['end']) occ-end @endif @if ($c['pinned']) occ-pinned @endif" data-pinned="{{ $c['pinned'] ? 1 : 0 }}" data-booking="{{ $c['booking_id'] }}" aria-label="{{ $c['title'] }}" data-tip="{{ $c['booking_id'] }}" data-tip-unit="{{ $col['named'] ? $col['inventory_no'] : 'безіменне місце' }}" data-tip-note="{{ $c['pinned'] ? 'закріплено, ще не видано' : '' }}" data-product="{{ $m['product_id'] }}" data-date="{{ $date }}" wire:click="select({{ $m['product_id'] }}, '{{ $date }}')">
                                                    @if ($c['start'] && $c['pinned'])<span class="occ-mark" data-occ="pin">{{ $mPinned }}</span>@elseif ($c['start'])<span class="occ-mark" data-occ="start">{{ $mStart }}</span>@endif
                                                    @if ($c['verbal'])<span class="occ-mark" data-occ="verbal">{{ $mVerbal }}</span>@endif
                                                    @if ($c['end'])<span class="occ-mark" data-occ="end">{{ $mEnd }}</span>@endif
                                                </td>
                                            @elseif ($c['kind'] === 'transit')
                                                <td class="{{ $base }} occ-transit occ-t-{{ $c['transit'] }}" data-transit="{{ $c['transit'] }}" data-open="{{ $c['open'] ? 1 : 0 }}" title="{{ $c['title'] }}">{{ $c['word'] }}</td>
                                            @else
                                                <td class="{{ $base }} occ-state occ-s-{{ $c['state'] }}" data-state="{{ $c['state'] }}" title="{{ $c['title'] }}">{{ $c['word'] }}</td>
                                            @endif
                                        @endforeach
                                        @php $l = $m['lane'][$date] ?? null; @endphp
                                        @if ($l === null)
                                            <td class="occ-cell occ-lane @if ($wk) occ-wk @endif"></td>
                                        @else
                                            <td class="occ-cell occ-lane occ-bk occ-c{{ $l['colour'] }} @if ($l['verbal']) occ-verbal @endif @if ($l['over']) occ-over @endif" data-lane="{{ $l['count'] }}" data-over="{{ $l['over'] ? 1 : 0 }}" aria-label="Без речі, брони: {{ implode(', ', $l['booking_ids']) }}" data-tip="{{ implode(',', $l['booking_ids']) }}" data-tip-unit="без речі" data-tip-note="" data-product="{{ $m['product_id'] }}" data-date="{{ $date }}" wire:click="select({{ $m['product_id'] }}, '{{ $date }}')">{{ $l['count'] }}@if ($l['verbal'])<span class="occ-mark" data-occ="verbal">{{ $mVerbal }}</span>@endif</td>
                                        @endif
                                    @endforeach
                                @endforeach
                            </tr>
                        @endforeach
                @else
                    <tr><td data-occ="empty">@if ($grid['tab'] !== null) На цій вкладці @else На дошці @endif моделей, що мають бронювання в цьому місяці або одиниці, немає (з урахуванням фільтрів).</td></tr>
                @endif
            </tbody>
        </table>
    </div>
    </div>
</x-filament-panels::page>
