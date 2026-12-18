{{--
    docs/tasks/P-60-orders-admin.md: block "Позиції". `$groups` is
    ['rental' => Collection, 'sale' => Collection] from OrderCardPresenter.
    Rental and sale are separate groups; a rental row carries its booking.
    P-283: the head, the rows and the closing row all walk ONE list, `$cols` (the user's own order of the movable
    columns, cut to the ones the group has); the row number and the thumbnail columns stand first in each, in that
    order, and neither is in the list.
    `$reorderable` (the order card only) puts a grip in every head; the list screen shows the order, not the grips.
--}}
@php
    use App\Enums\OrderItemColumn;
    use App\Modules\Orders\Filament\OrderCardPresenter as P;

    $columns = $columns ?? OrderItemColumn::defaultOrder();
    $reorderable = $reorderable ?? false;
@endphp

{{--
    P-250: the explanations are folded behind the "Інфо" link that stands under the rental table, where the
    short heads "30%" and "Застава" need them. The state is Alpine's and starts folded; `wire:key` carries the
    order, so another order brings a new element and the open state does not follow the reader to it.
--}}
<div class="fi-orders-groups" x-data="{ info: false }" wire:key="order-items-{{ $orderId ?? 'none' }}">
    @foreach (['rental' => __('Оренда'), 'sale' => __('Продаж')] as $key => $title)
        @php
            $items = $groups[$key] ?? collect();
            $cols = OrderItemColumn::forGroup($columns, $key === 'rental');
            // P-287: a term that is one for the whole group is said once, in the group's row, and its column is gone. The
            // stored order is untouched (`$columns` still holds "term" where the user put it): the rest keeps its places.
            $sharedTerm = $key === 'rental' && $items->isNotEmpty() ? P::sharedTerm($items) : null;
            if ($sharedTerm !== null) {
                $cols = array_values(array_filter($cols, fn ($c) => $c !== OrderItemColumn::Term));
            }
        @endphp
        {{-- P-288: `adm-rows` is on the group, which is the wrapper of the table: the tables of this file are matched by their literal class (`fi-orders-table`) all over the tests, and the group holds ONE table each (rental, sale), so the class lights both. --}}
        <div class="fi-orders-group adm-rows" data-group="{{ $key }}"@if ($items->isEmpty()) data-group-empty @endif>
            <h3 class="fi-orders-group-title">{{ $title }} <span class="fi-orders-muted">({{ $items->count() }})</span>@if ($sharedTerm !== null) <span data-group-term>· {{ \App\Modules\Rental\ShopTime::span($sharedTerm[0], $sharedTerm[1], null, false) }}</span>@endif</h3>

            @if ($items->isEmpty())
                <p class="fi-orders-muted">{{ __('Позицій немає.') }}</p>
            @else
                @php
                    // P-285: the head carries the year only when ONE year is every date of this table (and the owner chose it so).
                    $headYear = $key === 'rental'
                        ? \App\Modules\Rental\ShopTime::headingYear($items->filter(fn ($i) => $i->rentalBooking !== null)->map(fn ($i) => [$i->rentalBooking->date_from, $i->rentalBooking->date_to])->values())
                        : null;
                    $daysPlace = \App\Modules\Rental\ShopTime::daysPlace();
                @endphp
                <table class="fi-orders-table">
                    <thead>
                        {{--
                            P-283: a column is dragged by its grip only (as a block is, P-252). The grip is a real element, `.adm-ord-colgrip`,
                            the first thing in every head but the row number's and the thumbnail's (empty and `aria-hidden`: the heads'
                            words stay the only text), and SortableJS takes the drag by `handle:` on it: what is pressed IS what is drawn,
                            there is no strip of a number of pixels beside it to drift off the sign (it did, in the right-aligned columns:
                            the owner, 2026-10-14). Neither the row number nor the thumbnail head is draggable and nothing drops before
                            either. `data-column-order` is the user's whole
                            order, `data-group-columns` this table's own (sale has fewer): the drop moves one of the own and the answer
                            is the whole order. The heads are put back at once; the stored order draws the rest, a refused drop
                            leaves nothing to undo.
                        --}}
                        <tr @if ($reorderable) data-items-column-head data-column-order="{{ OrderItemColumn::implode($columns) }}" data-group-columns="{{ OrderItemColumn::implode($cols) }}" x-init="Sortable.create($el, { draggable: 'th:not(.fi-orders-thumb-head):not(.adm-ord-numhead)', handle: '.adm-ord-colgrip', animation: 150, onEnd: async (e) => { let heads = Array.from($el.querySelectorAll('th:not(.fi-orders-thumb-head):not(.adm-ord-numhead)')); $el.removeChild(e.item); let rest = heads.filter((h) => h !== e.item); if (rest[e.oldDraggableIndex]) { $el.insertBefore(e.item, rest[e.oldDraggableIndex]) } else { $el.appendChild(e.item) } if (e.oldDraggableIndex === e.newDraggableIndex) { return } let own = $el.dataset.groupColumns.split(','); own.splice(e.newDraggableIndex, 0, own.splice(e.oldDraggableIndex, 1)[0]); let mine = new Set(own); let full = $el.dataset.columnOrder.split(',').map((k) => mine.has(k) ? own.shift() : k); try { await $wire.reorderItemColumns(full) } catch (err) {} } })" @endif>
                            <th class="fi-orders-num adm-ord-numhead">№</th>
                            <th class="fi-orders-thumb-head"></th>
                            @foreach ($cols as $col)
                                {!! $col->numeric() ? '<th class="fi-orders-num">' : ($col->value === 'name' ? '<th class="adm-ord-name">' : '<th>') !!}{!! $reorderable ? '<span class="adm-ord-colgrip" aria-hidden="true"></span>' : '' !!}{{ __($col->title()) }}{{ $col->value === 'term' && $headYear !== null ? ', '.$headYear : '' }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @php $dateTones = $key === 'rental' ? P::dateTones($items) : []; @endphp
                        @foreach ($items as $item)
                            @php $booking = $item->rentalBooking; @endphp
                            @php $thumb = P::thumbnail($item); @endphp
                            <tr>
                                <td class="fi-orders-num">{{ $loop->index + 1 }}</td>
                                <td class="fi-orders-thumb">
                                    @if ($thumb !== null)
                                        <img class="fi-orders-thumb-img" src="{{ $thumb['src'] }}" alt="" loading="lazy" @if ($thumb['width']) width="{{ $thumb['width'] }}" @endif @if ($thumb['height']) height="{{ $thumb['height'] }}" @endif>
                                    @endif
                                </td>
                                {{-- P-283: the cells follow the head's list; the tone (P-267) hangs on the term cell, so it travels with it. --}}
                                @php
                                    $row = $loop->index;
                                    $plan = $booking === null ? OrderItemColumn::withoutBooking($cols) : array_map(fn ($c) => ['column' => $c, 'span' => 1], $cols);
                                @endphp
                                @foreach ($plan as $cell)
                                    @switch($cell['column']?->value)
                                        @case('name')
                                            <td class="adm-ord-name">
                                                {{-- P-173: the snapshot is the link text; the target is the product by its key, no query per row. --}}
                                                @if ($item->catalogue_product_id !== null)
                                                    <a class="adm-ord-product-link" href="{{ \App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource::getUrl('edit', ['record' => $item->catalogue_product_id]) }}" target="_blank" rel="noopener">
                                                        @if (filled($item->name_snapshot))
                                                            {{ $item->name_snapshot }}
                                                        @else
                                                            <span class="fi-orders-muted">{{ __(P::NO_NAME) }}</span>
                                                        @endif
                                                    </a>
                                                @elseif (filled($item->name_snapshot))
                                                    {{ $item->name_snapshot }}
                                                @else
                                                    <span class="fi-orders-muted">{{ __(P::NO_NAME) }}</span>
                                                @endif
                                                @if (P::productIsGone($item))
                                                    <span class="fi-orders-gone">{{ __(P::PRODUCT_GONE) }}</span>
                                                @elseif (($current = P::currentName($item)) === null)
                                                    <div class="fi-orders-current fi-orders-muted">{{ __(P::NO_CURRENT_NAME) }}</div>
                                                @elseif (! filled($item->name_snapshot) || P::nameDiffers($item))
                                                    {{-- P-71: shown only when it differs from the snapshot; equal names say nothing twice. No "changed" mark (P-69 decision). --}}
                                                    <div class="fi-orders-current">
                                                        <span class="fi-orders-current-label">{{ __('Актуальна назва:') }}</span> {{ $current }}
                                                    </div>
                                                @endif
                                                {{-- P-543, widened by P-573: the variant CHOSEN on the line (the line's role, not the variant's state) and what is left for the dates. The word comes with the fact - this view neither names the roles nor picks between them. --}}
                                                @if (($chosen = P::chosen($item)) !== null)
                                                    <div class="fi-orders-current" data-order-chosen>
                                                        <span class="fi-orders-current-label">{{ $chosen['word'] }}:</span> {{ $chosen['label'] }}
                                                        @if ($chosen['left'] !== null)
                                                            <div class="fi-orders-muted" data-order-chosen-left>{{ $chosen['left'] }}</div>
                                                        @endif
                                                    </div>
                                                @endif
                                            </td>
                                            @break
                                        @case('quantity')
                                            <td class="fi-orders-num">{{ rtrim(rtrim((string) $item->quantity, '0'), '.') }}</td>
                                            @break
                                        @case('price')
                                            <td class="fi-orders-num">{{ P::money($item->unit_price) }}</td>
                                            @break
                                        @case('sum')
                                            <td class="fi-orders-num">{{ P::money($item->total_price) }}</td>
                                            @break
                                        @case('term')
                                            {{-- P-267: the tone is a hint on the cell; the dates stay text, a reader who tells no colours loses nothing. --}}
                                            {{-- P-282: the term and its length are one cell; the dates come first, the length is the quieter part. The tone paints the whole cell. --}}
                                            {{-- P-282 (widths): the cell breaks in ONE place, between the two spans (the plain space between them); each span is unbreakable by its class, in order-card.css. No no-break space in the text: ShopTime::span() feeds the journals too. --}}
                                            @php
                                                $termClass = trim(($dateTones[$row] ?? null ? 'adm-ord-dates adm-ord-dates--'.$dateTones[$row] : '').($daysPlace === 'inline' ? ' adm-ord-term--inline' : ''));
                                            @endphp
                                            {{-- P-285: the owner chooses where the length stands. Under: it is a block of its own, the second line. Inline: the whole cell is one line. --}}
                                            <td @if ($termClass !== '') class="{{ $termClass }}" @endif><span class="adm-ord-term-dates">{{ \App\Modules\Rental\ShopTime::span($booking->date_from, $booking->date_to, null, $headYear !== null) }}</span> <span class="fi-orders-muted adm-ord-term-days{{ $daysPlace === 'inline' ? '' : ' adm-ord-term-days--under' }}">({{ P::days((int) $booking->billed_days) }})</span></td>
                                            @break
                                        @case('weekend')
                                            <td>{{ $booking->is_weekend ? __('так') : __('ні') }}</td>
                                            @break
                                        @case('prepay')
                                            <td class="fi-orders-num fi-orders-prepay">
                                                @if (($prepay = P::prepayment($item->total_price)) === null)
                                                    <span class="fi-orders-muted">—</span>
                                                @else
                                                    {{ $prepay }}
                                                @endif
                                            </td>
                                            @break
                                        @case('deposit')
                                            <td class="fi-orders-deposit">
                                                @if ($booking->deposit_amount === null)
                                                    <span class="fi-orders-muted" title="{{ __(P::DEPOSIT_UNKNOWN_HINT) }}">{{ __(P::DEPOSIT_UNKNOWN) }}</span>
                                                @else
                                                    {{ P::money($booking->deposit_amount) }}
                                                @endif
                                            </td>
                                            @break
                                        @default
                                            <td colspan="{{ $cell['span'] }}"><span class="fi-orders-muted">{{ __('бронювання немає') }}</span></td>
                                    @endswitch
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                    @if ($key === 'rental' && $items->count() > 1)
                        {{-- P-275: the closing row is a tfoot, not a last row of the tbody, so the hover rule of the rows never reaches it. --}}
                        @php $total = P::itemTotals($items); @endphp
                        <tfoot data-items-total>
                            <tr class="adm-ord-items-total">
                                <td></td>
                                <td></td>
                                @foreach ($cols as $col)
                                    @switch($col->value)
                                        @case('name')
                                            <td class="adm-ord-name">{{ __('Разом') }}</td>
                                            @break
                                        @case('quantity')
                                            <td class="fi-orders-num" data-total="quantity">{{ $total['quantity'] }}</td>
                                            @break
                                        @case('price')
                                            <td class="fi-orders-num" data-total="price"></td>
                                            @break
                                        @case('sum')
                                            <td class="fi-orders-num" data-total="sum">{{ $total['total'] }}</td>
                                            @break
                                        @case('term')
                                            <td class="fi-orders-num" data-total="days">{{ $total['days'] }}</td>
                                            @break
                                        @case('weekend')
                                            <td data-total="weekend">{{ $total['weekend'] }}</td>
                                            @break
                                        @case('prepay')
                                            <td class="fi-orders-num" data-total="prepay">
                                                @if ($total['prepay_state'] === 'none')
                                                    <span class="fi-orders-muted">—</span>
                                                @else
                                                    {{ $total['prepay'] }}
                                                    @if ($total['prepay_state'] === 'partial')
                                                        <span class="fi-orders-muted">({{ __(':n без суми', ['n' => $total['prepay_missing']]) }})</span>
                                                    @endif
                                                @endif
                                            </td>
                                            @break
                                        @case('deposit')
                                            <td data-total="deposit">
                                                @if ($total['deposit_state'] === 'none')
                                                    <span class="fi-orders-muted" title="{{ __(P::DEPOSIT_UNKNOWN_HINT) }}">{{ __(P::DEPOSIT_UNKNOWN) }}</span>
                                                @else
                                                    {{ $total['deposit'] }}
                                                    @if ($total['deposit_state'] === 'partial')
                                                        <span class="fi-orders-muted">({{ __(':n без застави', ['n' => $total['deposit_missing']]) }})</span>
                                                    @endif
                                                @endif
                                            </td>
                                            @break
                                    @endswitch
                                @endforeach
                            </tr>
                        </tfoot>
                    @endif
                </table>
                @if ($key === 'rental')
                    <div class="adm-ord-info">
                        <button type="button" class="adm-ord-info__link" data-order-items-info x-on:click="info = ! info" aria-expanded="false" x-bind:aria-expanded="info.toString()">{{ __('Інфо') }}</button>
                        <div class="adm-ord-info__panel" data-order-items-info-panel x-show="info" x-cloak>
                            <p class="fi-orders-muted fi-orders-note-prepay">{{ __(P::PREPAYMENT_NOTE) }}</p>
                            <p class="fi-orders-muted">{{ __('Застава «невідомо»:') }} {{ __(P::DEPOSIT_UNKNOWN_HINT) }}</p>
                        </div>
                    </div>
                @endif
            @endif
        </div>
    @endforeach
</div>
