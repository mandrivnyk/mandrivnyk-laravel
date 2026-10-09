{{--
    docs/tasks/P-60-orders-admin.md: block "Позиції". `$groups` is
    ['rental' => Collection, 'sale' => Collection] from OrderCardPresenter.
    Rental and sale are separate groups; a rental row carries its booking.
--}}
@php
    use App\Modules\Orders\Filament\OrderCardPresenter as P;
@endphp

<div class="fi-orders-groups">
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
                                <th>Дати</th>
                                <th class="fi-orders-num">Днів</th>
                                <th>Вихідні</th>
                                <th class="fi-orders-num">Ціна / Днів</th>
                                <th class="fi-orders-num">Бронь 30%, розрахунок</th>
                                <th>Застава, повертається</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($items as $item)
                            @php $booking = $item->rentalBooking; @endphp
                            @php $thumb = P::thumbnail($item); @endphp
                            <tr>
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
                                        <td colspan="6"><span class="fi-orders-muted">бронювання немає</span></td>
                                    @else
                                        <td>{{ $booking->date_from?->format('d.m.Y') }} — {{ $booking->date_to?->format('d.m.Y') }}</td>
                                        <td class="fi-orders-num">{{ $booking->billed_days }}</td>
                                        <td>{{ $booking->is_weekend ? 'так' : 'ні' }}</td>
                                        <td class="fi-orders-num">
                                            @if (($perDay = P::perDay($booking->unit_price, $booking->billed_days)) === null)
                                                <span class="fi-orders-muted">—</span>
                                            @else
                                                {{ $perDay }}
                                            @endif
                                        </td>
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
                </table>
            @endif
        </div>
    @endforeach
    {{-- All three notes explain rental-only columns, so an order of sale lines
         alone (93 of the 1 707) would otherwise carry explanations of a table
         that is not on the screen. --}}
    @if (($groups['rental'] ?? collect())->isNotEmpty())
        <p class="fi-orders-muted fi-orders-note-perday">{{ P::PER_DAY_NOTE }}</p>
        <p class="fi-orders-muted fi-orders-note-prepay">{{ P::PREPAYMENT_NOTE }}</p>
        <p class="fi-orders-muted">Застава «невідомо»: {{ P::DEPOSIT_UNKNOWN_HINT }}</p>
    @endif
</div>
