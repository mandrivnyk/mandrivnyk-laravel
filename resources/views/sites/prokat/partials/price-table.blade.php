{{-- P-307: the rental price table. Variable: $table (RentalPriceTable::build()). It is a plain
     table and reads in full without JavaScript. The fold is CSS only: a checkbox and its label,
     so the page has no script to fail. Its rules are in public/css/storefront-catalogue.css (P-325; P-657 split the look into the set). Collapsed, the box is 400px high and scrolls. Prices only:
     nothing about the park's stock (ADR 0010). --}}
@php
    $days = trans('sites.price_table.days');
    $head = '<tr class="rental-price-table__repeat-head"><th scope="col">'.e(__('sites.price_table.name')).'</th>'
        .collect($days)->map(fn ($day) => '<th scope="col">'.e($day).'</th>')->implode('').'<th scope="col">'.e(__('sites.price_table.deposit')).'</th></tr>';
@endphp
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
                    <tr><th colspan="9" class="price-table-tr"><h3><a href="{{ $group['url'] }}">{{ $group['name'] }}</a></h3></th></tr>
                    @foreach ($group['rows'] as $row)
                        @if ($row['head_before']){!! $head !!}@endif
                        <tr>
                            <th scope="row"><a href="{{ $row['url'] }}">{{ $row['name'] }}</a></th>
                            @foreach ($row['prices'] as $price)
                                <td>{{ $price === null ? '—' : number_format($price, 0, '', ' ').' '.__('sites.category.currency') }}</td>
                            @endforeach
                            <td>@if ($row['deposit'] === null)—@else<x-storefront.deposit :sum="$row['deposit']" only="sum" />@endif</td>
                        </tr>
                    @endforeach
                @endforeach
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
