{{--
    docs/tasks/P-289-the-lines-of-an-order-as-tiles.md: the block "Позиції" as tiles. The same data as items.blade.php, in the
    same order, with the same words: a tile is a row stood on end. `$groups`, `$columns`, `$orderId` are the table's own.
    Chosen by `users.order_items_layout` (OrderResource::infolist); the list of orders never draws it.

    What is the SAME as the table, and read from the same places:
    - the fields walk `$cols`, the user's own order of the movable columns (P-283) cut to the ones the group has, with the
      term dropped when it is said once in the group's title (P-287). There is no second list here. The handles of P-283 are
      the heads' and there are no heads in a tile: they are gone, and the ORDER they set stays. To change it the reader
      goes back to the table, and the page says so (the title of the layout button and the "Інфо" panel).
    - a rental line without a booking says "бронювання немає" ONCE, as one wide field (OrderItemColumn::withoutBooking()),
      not four empty ones.
    - the closing strip is P-275's closing row with its rules: the days and the weekend are never added, a figure a line
      does not have is never taken for nought, and the count of such lines stands beside the sum in words.
    - P-285, `month_word_head`: the table writes the year in the head of the term column. A tile has no head, so the year
      stands in the title of the group ("Оренда, 2026") and ONLY when it is one for the whole group (ShopTime::headingYear(),
      the same test as the table's); then the tiles write the dates without it. When the years differ, or the term is said
      once in the title already (P-287), nothing is added to the title and the tiles write their years themselves.

    P-286 (the grid) does NOT apply here, on purpose. Its selectors name `.fi-orders-group`, `.adm-rows` and `.fi-ta-table`
    and then `th`/`td`. This group carries none of those three classes (its own is `adm-ord-tilegroup`) and the block has
    no `th` or `td` at all, so none of the four choices can draw a line across a tile or around a field. The tile's own
    frame is the same in all four. A group that took `.fi-orders-group` here would be matched by the grid again.
--}}
@php
    use App\Enums\OrderItemColumn;
    use App\Modules\Orders\Filament\OrderCardPresenter as P;

    $columns = $columns ?? OrderItemColumn::defaultOrder();
@endphp

<div class="fi-orders-groups adm-ord-tiles" data-items-layout="tiles" x-data="{ info: false }" wire:key="order-items-{{ $orderId ?? 'none' }}">
    @foreach (['rental' => 'Оренда', 'sale' => 'Продаж'] as $key => $title)
        @php
            $items = $groups[$key] ?? collect();
            $cols = OrderItemColumn::forGroup($columns, $key === 'rental');
            $sharedTerm = $key === 'rental' && $items->isNotEmpty() ? P::sharedTerm($items) : null;
            if ($sharedTerm !== null) {
                $cols = array_values(array_filter($cols, fn ($c) => $c !== OrderItemColumn::Term));
            }
            $headYear = $key === 'rental' && $items->isNotEmpty()
                ? \App\Modules\Rental\ShopTime::headingYear($items->filter(fn ($i) => $i->rentalBooking !== null)->map(fn ($i) => [$i->rentalBooking->date_from, $i->rentalBooking->date_to])->values())
                : null;
            // The year goes to the title only while the term column is there to have carried it.
            $titleYear = $sharedTerm === null ? $headYear : null;
        @endphp
        <div class="adm-ord-tilegroup" data-group="{{ $key }}"@if ($items->isEmpty()) data-group-empty @endif>
            <h3 class="fi-orders-group-title">{{ $title }}@if ($titleYear !== null)<span data-group-year>, {{ $titleYear }}</span>@endif <span class="fi-orders-muted">({{ $items->count() }})</span>@if ($sharedTerm !== null) <span data-group-term>· {{ \App\Modules\Rental\ShopTime::span($sharedTerm[0], $sharedTerm[1], null, false) }}</span>@endif</h3>

            @if ($items->isEmpty())
                <p class="fi-orders-muted">Позицій немає.</p>
            @else
                @php
                    $daysPlace = \App\Modules\Rental\ShopTime::daysPlace();
                    $dateTones = $key === 'rental' ? P::dateTones($items) : [];
                @endphp
                <div class="adm-ord-tilegrid">
                    @foreach ($items as $item)
                        @php
                            $booking = $item->rentalBooking;
                            $thumb = P::thumbnail($item);
                            $row = $loop->index;
                            $plan = $booking === null ? OrderItemColumn::withoutBooking($cols) : array_map(fn ($c) => ['column' => $c, 'span' => 1], $cols);
                        @endphp
                        <article class="adm-ord-tile" data-tile>
                            <div class="adm-ord-tile__lead">
                                <span class="adm-ord-tile__no" data-tile-no>{{ $loop->index + 1 }}</span>
                                @if ($thumb !== null)
                                    <img class="fi-orders-thumb-img" src="{{ $thumb['src'] }}" alt="" loading="lazy" @if ($thumb['width']) width="{{ $thumb['width'] }}" @endif @if ($thumb['height']) height="{{ $thumb['height'] }}" @endif>
                                @endif
                            </div>
                            <dl class="adm-ord-tile__fields">
                                @foreach ($plan as $cell)
                                    @switch($cell['column']?->value)
                                        @case('name')
                                            <div class="adm-ord-field adm-ord-field--name" data-field="name"><dt>Назва</dt><dd>
                                                @if ($item->catalogue_product_id !== null)
                                                    <a class="adm-ord-product-link" href="{{ \App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource::getUrl('edit', ['record' => $item->catalogue_product_id]) }}" target="_blank" rel="noopener">
                                                        @if (filled($item->name_snapshot))
                                                            {{ $item->name_snapshot }}
                                                        @else
                                                            <span class="fi-orders-muted">{{ P::NO_NAME }}</span>
                                                        @endif
                                                    </a>
                                                @elseif (filled($item->name_snapshot))
                                                    {{ $item->name_snapshot }}
                                                @else
                                                    <span class="fi-orders-muted">{{ P::NO_NAME }}</span>
                                                @endif
                                                @if (P::productIsGone($item))
                                                    <span class="fi-orders-gone">{{ P::PRODUCT_GONE }}</span>
                                                @elseif (($current = P::currentName($item)) === null)
                                                    <div class="fi-orders-current fi-orders-muted">{{ P::NO_CURRENT_NAME }}</div>
                                                @elseif (! filled($item->name_snapshot) || P::nameDiffers($item))
                                                    <div class="fi-orders-current">
                                                        <span class="fi-orders-current-label">Актуальна назва:</span> {{ $current }}
                                                    </div>
                                                @endif
                                            </dd></div>
                                            @break
                                        @case('quantity')
                                            <div class="adm-ord-field" data-field="quantity"><dt>К-сть</dt><dd>{{ rtrim(rtrim((string) $item->quantity, '0'), '.') }}</dd></div>
                                            @break
                                        @case('price')
                                            <div class="adm-ord-field" data-field="price"><dt>Ціна</dt><dd>{{ P::money($item->unit_price) }}</dd></div>
                                            @break
                                        @case('sum')
                                            <div class="adm-ord-field" data-field="sum"><dt>Сума</dt><dd>{{ P::money($item->total_price) }}</dd></div>
                                            @break
                                        @case('term')
                                            @php
                                                $fieldClass = ($dateTones[$row] ?? null) ? ' adm-ord-dates adm-ord-dates--'.$dateTones[$row] : '';
                                                $fieldClass .= $daysPlace === 'inline' ? ' adm-ord-term--inline' : '';
                                            @endphp
                                            <div class="adm-ord-field{{ $fieldClass }}" data-field="term"><dt>Строк</dt><dd><span class="adm-ord-term-dates">{{ \App\Modules\Rental\ShopTime::span($booking->date_from, $booking->date_to, null, $headYear !== null) }}</span> <span class="fi-orders-muted adm-ord-term-days{{ $daysPlace === 'inline' ? '' : ' adm-ord-term-days--under' }}">({{ P::days((int) $booking->billed_days) }})</span></dd></div>
                                            @break
                                        @case('weekend')
                                            <div class="adm-ord-field" data-field="weekend"><dt>Вихідні</dt><dd>{{ $booking->is_weekend ? 'так' : 'ні' }}</dd></div>
                                            @break
                                        @case('prepay')
                                            <div class="adm-ord-field" data-field="prepay"><dt>30%</dt><dd>
                                                @if (($prepay = P::prepayment($item->total_price)) === null)
                                                    <span class="fi-orders-muted">—</span>
                                                @else
                                                    {{ $prepay }}
                                                @endif
                                            </dd></div>
                                            @break
                                        @case('deposit')
                                            <div class="adm-ord-field" data-field="deposit"><dt>Застава</dt><dd>
                                                @if ($booking->deposit_amount === null)
                                                    <span class="fi-orders-muted" title="{{ P::DEPOSIT_UNKNOWN_HINT }}">{{ P::DEPOSIT_UNKNOWN }}</span>
                                                @else
                                                    {{ P::money($booking->deposit_amount) }}
                                                @endif
                                            </dd></div>
                                            @break
                                        @default
                                            <div class="adm-ord-field adm-ord-field--wide" data-field="no-booking"><dd><span class="fi-orders-muted">бронювання немає</span></dd></div>
                                    @endswitch
                                @endforeach
                            </dl>
                        </article>
                    @endforeach
                </div>
                @if ($key === 'rental' && $items->count() > 1)
                    @php $total = P::itemTotals($items); @endphp
                    <div class="adm-ord-tiles-total" data-items-total>
                        <strong>Разом</strong>
                        @foreach ($cols as $col)
                            @switch($col->value)
                                @case('quantity')
                                    <span class="adm-ord-total" data-total="quantity"><span class="adm-ord-total__label">К-сть</span> {{ $total['quantity'] }}</span>
                                    @break
                                @case('sum')
                                    <span class="adm-ord-total" data-total="sum"><span class="adm-ord-total__label">Сума</span> {{ $total['total'] }}</span>
                                    @break
                                @case('term')
                                    @if ($total['days'] !== null)
                                        <span class="adm-ord-total" data-total="days"><span class="adm-ord-total__label">Строк</span> {{ $total['days'] }}</span>
                                    @endif
                                    @break
                                @case('weekend')
                                    @if ($total['weekend'] !== null)
                                        <span class="adm-ord-total" data-total="weekend"><span class="adm-ord-total__label">Вихідні</span> {{ $total['weekend'] }}</span>
                                    @endif
                                    @break
                                @case('prepay')
                                    <span class="adm-ord-total" data-total="prepay"><span class="adm-ord-total__label">30%</span>
                                        @if ($total['prepay_state'] === 'none')
                                            <span class="fi-orders-muted">—</span>
                                        @else
                                            {{ $total['prepay'] }}
                                            @if ($total['prepay_state'] === 'partial')
                                                <span class="fi-orders-muted">({{ $total['prepay_missing'] }} без суми)</span>
                                            @endif
                                        @endif
                                    </span>
                                    @break
                                @case('deposit')
                                    <span class="adm-ord-total" data-total="deposit"><span class="adm-ord-total__label">Застава</span>
                                        @if ($total['deposit_state'] === 'none')
                                            <span class="fi-orders-muted" title="{{ P::DEPOSIT_UNKNOWN_HINT }}">{{ P::DEPOSIT_UNKNOWN }}</span>
                                        @else
                                            {{ $total['deposit'] }}
                                            @if ($total['deposit_state'] === 'partial')
                                                <span class="fi-orders-muted">({{ $total['deposit_missing'] }} без застави)</span>
                                            @endif
                                        @endif
                                    </span>
                                    @break
                            @endswitch
                        @endforeach
                    </div>
                @endif
                @if ($key === 'rental')
                    <div class="adm-ord-info">
                        <button type="button" class="adm-ord-info__link" data-order-items-info x-on:click="info = ! info" aria-expanded="false" x-bind:aria-expanded="info.toString()">Інфо</button>
                        <div class="adm-ord-info__panel" data-order-items-info-panel x-show="info" x-cloak>
                            <p class="fi-orders-muted fi-orders-note-prepay">{{ P::PREPAYMENT_NOTE }}</p>
                            <p class="fi-orders-muted">Застава «невідомо»: {{ P::DEPOSIT_UNKNOWN_HINT }}</p>
                            <p class="fi-orders-muted" data-tiles-order-note>{{ P::TILES_ORDER_NOTE }}</p>
                        </div>
                    </div>
                @endif
            @endif
        </div>
    @endforeach
</div>
