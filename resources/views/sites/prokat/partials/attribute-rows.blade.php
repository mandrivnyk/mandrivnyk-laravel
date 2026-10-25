{{-- P-459: one table of characteristic rows. It is included twice on a product page - the first seven rows, and the rest inside the <details>
     below them - so the markup of a row lives in one place and the two tables cannot drift apart. $rows: slices of $attributes['rows']. --}}
<table>
    <tbody>
        @foreach ($rows as $row)
            <tr>
                <th scope="row">{{ $row['name'] }}</th>
                <td>
                    <ul>
                        @foreach ($row['entries'] as $entry)
                            <li class="attribute-value">
                                <span class="value-text">{{ $entry['text'] }}</span>
                                @if ($entry['variant'] !== null)
                                    <small class="variant-only">({{ __('sites.product.variant_only') }}: {{ implode(', ', array_filter([__('sites.product.state_'.$entry['variant']['state']), $entry['variant']['name'], $entry['variant']['article'] === null ? null : __('sites.product.article_short').' '.$entry['variant']['article']])) }})</small>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </td>
            </tr>
        @endforeach
    </tbody>
</table>
