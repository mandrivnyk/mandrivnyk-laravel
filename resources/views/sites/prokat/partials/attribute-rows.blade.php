{{-- P-519: the one table of characteristic rows, in the tab of the product page. The table carries its OWN class (attribute-table), so its look
     does not depend on a section around it. $rows: $attributes['rows']. --}}
<table class="attribute-table">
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
