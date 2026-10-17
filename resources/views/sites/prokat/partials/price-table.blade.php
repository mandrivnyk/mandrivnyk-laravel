{{-- P-307: the rental price table. Variable: $table (RentalPriceTable::build()). It is a plain
     table and reads in full without JavaScript. The fold is CSS only: a checkbox and its label,
     so the page has no script to fail. Collapsed, the box is 400px high and scrolls. Prices only:
     nothing about the park's stock (ADR 0010). --}}
@php
    $days = trans('sites.price_table.days');
    $head = '<tr class="rental-price-table__repeat-head"><th scope="col">'.e(__('sites.price_table.name')).'</th>'
        .collect($days)->map(fn ($day) => '<th scope="col">'.e($day).'</th>')->implode('').'</tr>';
@endphp
<style>
    .rental-price-table__scroll { overflow: auto; border: 1px solid #d8e1d5; }
    .rental-price-table__scroll.is-collapsed { max-height: 400px; }
    .rental-price-table__fold:checked ~ .rental-price-table__scroll.is-collapsed { max-height: none; }
    .rental-price-table__table { width: 100%; min-width: 720px; border-collapse: collapse; }
    .rental-price-table__table th, .rental-price-table__table td { padding: 8px 12px; border-bottom: 1px solid #e1e7df; text-align: center; }
    .rental-price-table__table th[scope="row"], .rental-price-table__table .rental-price-table__repeat-head th:first-child { text-align: left; }
    .rental-price-table__table .rental-price-table__repeat-head th { background: #eaf3e8; }
    .rental-price-table__fold { position: absolute; opacity: 0; pointer-events: none; }
    .rental-price-table__toggle { display: inline-block; margin-top: 14px; padding: 10px 17px; border: 1px solid #e0aa27; border-radius: 7px; background: #ffec64; cursor: pointer; }
    .rental-price-table__fold:focus-visible ~ .rental-price-table__toggle { outline: 2px solid #253345; }
    .rental-price-table__toggle-collapse, .rental-price-table__fold:checked ~ .rental-price-table__toggle .rental-price-table__toggle-expand { display: none; }
    .rental-price-table__fold:checked ~ .rental-price-table__toggle .rental-price-table__toggle-collapse { display: inline; }
</style>
<section class="rental-price-table">
    <header class="rental-price-table__header">
        <h2>{{ __('sites.price_table.title') }}</h2>
        <p>{{ __('sites.price_table.description') }}</p>
    </header>
    @if ($table['collapsible'])
        <input type="checkbox" id="rental-price-table-fold" class="rental-price-table__fold" aria-label="{{ __('sites.price_table.expand') }}">
    @endif
    <div class="rental-price-table__scroll{{ $table['collapsible'] ? ' is-collapsed' : '' }}">
        <table class="rental-price-table__table" summary="{{ __('sites.price_table.summary') }}">
            <thead>{!! $head !!}</thead>
            <tbody>
                @foreach ($table['groups'] as $group)
                    <tr><th colspan="8" class="price-table-tr"><h3><a href="{{ $group['url'] }}">{{ $group['name'] }}</a></h3></th></tr>
                    @foreach ($group['rows'] as $row)
                        @if ($row['head_before']){!! $head !!}@endif
                        <tr>
                            <th scope="row"><a href="{{ $row['url'] }}">{{ $row['name'] }}</a></th>
                            @foreach ($row['prices'] as $price)
                                <td>{{ $price === null ? '—' : number_format($price, 0, '', ' ').' '.__('sites.category.currency') }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                @endforeach
                {!! $head !!}
            </tbody>
        </table>
    </div>
    @if ($table['collapsible'])
        <label for="rental-price-table-fold" class="rental-price-table__toggle">
            <span class="rental-price-table__toggle-expand">{{ __('sites.price_table.expand') }}</span>
            <span class="rental-price-table__toggle-collapse">{{ __('sites.price_table.collapse') }}</span>
        </label>
    @endif
    <p class="rental-price-table__note">{{ __('sites.price_table.weekend_note') }}</p>
    <p class="rental-price-table__note">{{ __('sites.price_table.corporate_note') }}</p>
</section>
