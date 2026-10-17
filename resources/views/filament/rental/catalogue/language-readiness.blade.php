{{--
    P-302: language readiness of the catalogue, a window on the product list. `$report` is
    LanguageReadiness::report(). Styling: the panel-wide fi-clients-* classes, no utility
    classes (ADR 0019). seo_title / seo_description are not shown on purpose: the legacy shop
    builds them from masks (see LanguageReadiness).
--}}
@php
    $fields = \App\Modules\Rental\Catalogue\LanguageReadiness::FIELDS;
    $sections = [
        ['products', 'active', 'Активні товари (опубліковані)'],
        ['products', 'inactive', 'Неопубліковані товари: окремо, не змішано з активними'],
        ['categories', 'active', 'Активні категорії'],
        ['categories', 'inactive', 'Неактивні категорії'],
    ];
@endphp
<div data-language-readiness>
    @foreach ($sections as [$kind, $state, $title])
        @php($group = $report[$kind][$state])
        <h3>{{ $title }}: {{ $group['total'] }}</h3>
        <table class="fi-clients-table adm-rows" data-readiness-group="{{ $kind }}-{{ $state }}">
            <thead>
                <tr><th>Чого бракує</th><th>українською</th><th>російською</th></tr>
            </thead>
            <tbody>
                @foreach ($fields as $field => $label)
                    <tr>
                        <td>{{ $label }}</td>
                        <td data-cell="{{ $field }}-uk">{{ $group['counts'][$field]['uk'] }}</td>
                        <td data-cell="{{ $field }}-ru">{{ $group['counts'][$field]['ru'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if ($group['nameless']->isNotEmpty())
            <p class="fi-clients-muted">Без назви поіменно:</p>
            <ul data-nameless="{{ $kind }}-{{ $state }}">
                @foreach ($group['nameless'] as $row)
                    <li>
                        {{ $kind === 'products' ? 'товар' : 'категорія' }} {{ $row['legacy_id'] ?? '#'.$row['id'] }}
                        ({{ $row['slug'] }}):
                        без {{ collect($row['locales'])->map(fn ($l) => $l === 'uk' ? 'української' : 'російської')->implode(' і ') }} назви
                    </li>
                @endforeach
            </ul>
        @endif
    @endforeach
</div>
