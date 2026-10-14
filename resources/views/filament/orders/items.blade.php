{{--
    docs/tasks/P-60-orders-admin.md: block "Позиції". `$groups` is
    ['rental' => Collection, 'sale' => Collection] from OrderCardPresenter.
    Rental and sale are separate groups; a rental row carries its booking.
--}}
@php
    use App\Modules\Orders\Filament\OrderCardPresenter as P;
@endphp

{{--
    P-250: the explanations are folded behind the "Інфо" link that stands under the rental table, where the
    short heads "30%" and "Застава" need them. The state is Alpine's and starts folded; `wire:key` carries the
    order, so another order brings a new element and the open state does not follow the reader to it.
--}}
<div class="fi-orders-groups" x-data="{ info: false }" wire:key="order-items-{{ $orderId ?? 'none' }}">
    @foreach (['rental' => 'Оренда', 'sale' => 'Продаж'] as $key => $title)
        @php $items = $groups[$key] ?? collect(); @endphp
        <div class="fi-orders-group" data-group="{{ $key }}">
            <h3 class="fi-orders-group-title">{{ $title }} <span class="fi-orders-muted">({{ $items->count() }})</span></h3>

            @if ($items->isEmpty())
                <p class="fi-orders-muted">Позицій немає.</p>
            @else
                <table class="fi-orders-table">
                    <thead>
                        <tr>
                            <th class="fi-orders-thumb-head"></th>
                            <th>Назва</th>
                            <th class="fi-orders-num">К-сть</th>
                            <th class="fi-orders-num">Ціна</th>
                            <th class="fi-orders-num">Сума</th>
                            @if ($key === 'rental')
                                <th>Строк</th>
                                <th>Вихідні</th>
                                <th class="fi-orders-num">30%</th>
                                <th>Застава</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @php $dateTones = $key === 'rental' ? P::dateTones($items) : []; @endphp
                        @foreach ($items as $item)
                            @php $booking = $item->rentalBooking; @endphp
                            @php $thumb = P::thumbnail($item); @endphp
                            <tr @if ($key === 'rental') class="adm-ord-item-row" @endif>
                                <td class="fi-orders-thumb">
                                    @if ($thumb !== null)
                                        <img class="fi-orders-thumb-img" src="{{ $thumb['src'] }}" alt="" loading="lazy" @if ($thumb['width']) width="{{ $thumb['width'] }}" @endif @if ($thumb['height']) height="{{ $thumb['height'] }}" @endif>
                                    @endif
                                </td>
                                <td>
                                    {{-- P-173: the snapshot is the link text; the target is the product by its key, no query per row. --}}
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
                                        {{-- P-71: shown only when it differs from the snapshot; equal names say nothing twice. No "changed" mark (P-69 decision). --}}
                                        <div class="fi-orders-current">
                                            <span class="fi-orders-current-label">Актуальна назва:</span> {{ $current }}
                                        </div>
                                    @endif
                                </td>
                                <td class="fi-orders-num">{{ rtrim(rtrim((string) $item->quantity, '0'), '.') }}</td>
                                <td class="fi-orders-num">{{ P::money($item->unit_price) }}</td>
                                <td class="fi-orders-num">{{ P::money($item->total_price) }}</td>
                                @if ($key === 'rental')
                                    @if ($booking === null)
                                        <td colspan="4"><span class="fi-orders-muted">бронювання немає</span></td>
                                    @else
                                        {{-- P-267: the tone is a hint on the cell; the dates stay text, a reader who tells no colours loses nothing. --}}
                                        {{-- P-282: the term and its length are one cell; the dates come first, the length is the quieter part. The tone paints the whole cell. --}}
                                        <td @if ($dateTones[$loop->index] ?? null) class="adm-ord-dates adm-ord-dates--{{ $dateTones[$loop->index] }}" @endif>{{ \App\Modules\Rental\ShopTime::span($booking->date_from, $booking->date_to) }} <span class="fi-orders-muted">({{ P::days((int) $booking->billed_days) }})</span></td>
                                        <td>{{ $booking->is_weekend ? 'так' : 'ні' }}</td>
                                        <td class="fi-orders-num fi-orders-prepay">
                                            @if (($prepay = P::prepayment($item->total_price)) === null)
                                                <span class="fi-orders-muted">—</span>
                                            @else
                                                {{ $prepay }}
                                            @endif
                                        </td>
                                        <td class="fi-orders-deposit">
                                            @if ($booking->deposit_amount === null)
                                                <span class="fi-orders-muted" title="{{ P::DEPOSIT_UNKNOWN_HINT }}">{{ P::DEPOSIT_UNKNOWN }}</span>
                                            @else
                                                {{ P::money($booking->deposit_amount) }}
                                            @endif
                                        </td>
                                    @endif
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                    @if ($key === 'rental' && $items->count() > 1)
                        {{-- P-275: the closing row is a tfoot, not a last row of the tbody, so the hover rule of the rows never reaches it. --}}
                        @php $total = P::itemTotals($items); @endphp
                        <tfoot data-items-total>
                            <tr class="adm-ord-items-total">
                                <td></td>
                                <td>Разом</td>
                                <td class="fi-orders-num" data-total="quantity">{{ $total['quantity'] }}</td>
                                <td class="fi-orders-num" data-total="price"></td>
                                <td class="fi-orders-num" data-total="sum">{{ $total['total'] }}</td>
                                <td class="fi-orders-num" data-total="days">{{ $total['days'] }}</td>
                                <td data-total="weekend">{{ $total['weekend'] }}</td>
                                <td class="fi-orders-num" data-total="prepay">
                                    @if ($total['prepay_state'] === 'none')
                                        <span class="fi-orders-muted">—</span>
                                    @else
                                        {{ $total['prepay'] }}
                                        @if ($total['prepay_state'] === 'partial')
                                            <span class="fi-orders-muted">({{ $total['prepay_missing'] }} без суми)</span>
                                        @endif
                                    @endif
                                </td>
                                <td data-total="deposit">
                                    @if ($total['deposit_state'] === 'none')
                                        <span class="fi-orders-muted" title="{{ P::DEPOSIT_UNKNOWN_HINT }}">{{ P::DEPOSIT_UNKNOWN }}</span>
                                    @else
                                        {{ $total['deposit'] }}
                                        @if ($total['deposit_state'] === 'partial')
                                            <span class="fi-orders-muted">({{ $total['deposit_missing'] }} без застави)</span>
                                        @endif
                                    @endif
                                </td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
                @if ($key === 'rental')
                    <div class="adm-ord-info">
                        <button type="button" class="adm-ord-info__link" data-order-items-info x-on:click="info = ! info" aria-expanded="false" x-bind:aria-expanded="info.toString()">Інфо</button>
                        <div class="adm-ord-info__panel" data-order-items-info-panel x-show="info" x-cloak>
                            <p class="fi-orders-muted fi-orders-note-prepay">{{ P::PREPAYMENT_NOTE }}</p>
                            <p class="fi-orders-muted">Застава «невідомо»: {{ P::DEPOSIT_UNKNOWN_HINT }}</p>
                        </div>
                    </div>
                @endif
            @endif
        </div>
    @endforeach
</div>
