{{-- P-592: «Порівняння» - the marked things side by side. Variables: $heading, $metaTitle, $metaDescription,
     $products (the catalogue's own cards, ProductCards::of - the columns), $rows (ProductComparison: name, cells,
     same), $marked (how many are on the list), $columns (how many can stand), $homeUrl, $noindex.

     «Лише різні» is a checkbox and a label, as the price table's fold is (P-325): the rows that are the same carry
     a class and CSS hides them - no script, so it works on a page that never ran one. Taking a column off is the
     script's, like every other change of the cookie. Nothing of the park (ADR 0010). --}}
@extends('sites.prokat.layouts.app', ['title' => $metaTitle, 'description' => $metaDescription])

@section('content')
    <h1>{{ $heading }}</h1>

    @if ($products !== [])
        @if ($marked > $columns)
            <p class="compare-more">{{ __('sites.lists.compare.too_many', ['marked' => $marked, 'columns' => $columns]) }}</p>
        @endif

        <div class="compare-switch">
            <input type="checkbox" id="compare-diff" class="compare-fold">
            <label for="compare-diff">{{ __('sites.lists.compare.diff') }}</label>
        </div>

        <div class="compare-scroll">
            <table class="compare-table">
                <thead>
                    <tr>
                        <td></td>
                        @foreach ($products as $product)
                            <th scope="col" data-compare-column="{{ $product['id'] }}">
                                <button type="button" class="list-remove" data-list-remove="compare" data-product="{{ $product['id'] }}" aria-label="{{ __('sites.lists.remove') }}" hidden>&times;</button>
                                <a href="{{ $product['url'] }}">
                                    @if ($product['image'])
                                        <x-catalogue.picture :image="$product['image']" :alt="$product['name']" />
                                    @endif
                                    <span>{{ $product['name'] }}</span>
                                </a>
                                {{-- P-596: the rates are rows of the table now, not a list under each name - one day of
                                     two things is read across one line, and «лише різні» hides a day they agree on.
                                     Printed in both places they would be the same number said twice. --}}
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr @class(['is-same' => $row['same']])>
                            <th scope="row">{{ $row['name'] }}</th>
                            @foreach ($row['cells'] as $cell)
                                <td>{{ $cell ?? '—' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if ($rows === [])
            <p class="list-empty">{{ __('sites.lists.compare.no_rows') }}</p>
        @endif
    @else
        <p class="list-empty">{{ __('sites.lists.compare.empty') }}</p>
        <p><a href="{{ $homeUrl }}">{{ __('sites.cart.continue') }}</a></p>
    @endif
@endsection
