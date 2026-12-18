{{--
    P-302: language readiness of the catalogue, a window on the product list. `$report` is
    LanguageReadiness::report(). Styling: the panel-wide fi-clients-* classes, no utility
    classes (ADR 0019). seo_title / seo_description are not shown on purpose: the legacy shop
    builds them from masks (see LanguageReadiness).

    P-675 (ADR 0041): the columns are `config('locales.content')` - uk, ru, de, en - and no
    longer the two that were written here; the table below them says where to START, by category.
--}}
@php
    $fields = \App\Modules\Rental\Catalogue\LanguageReadiness::FIELDS;
    $locales = \App\Support\LanguageNames::content();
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
                <tr>
                    <th>Чого бракує</th>
                    @foreach ($locales as $locale => $endonym)
                        <th data-locale="{{ $locale }}">{{ $endonym }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($fields as $field => $label)
                    <tr>
                        <td>{{ $label }}</td>
                        @foreach ($locales as $locale => $endonym)
                            <td data-cell="{{ $field }}-{{ $locale }}">{{ $group['counts'][$field][$locale] }}</td>
                        @endforeach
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
                        {{-- P-675: the endonym stands APART from the sentence, it is not declined into it.
                             «без російської назви» became «без Русский назви» the moment the word came from
                             the list of languages instead of the view - a screenshot said so. --}}
                        немає назви — {{ collect($row['locales'])->map(fn ($l) => $locales[$l] ?? $l)->implode(', ') }}
                    </li>
                @endforeach
            </ul>
        @endif
    @endforeach

    {{-- P-675: the same counting, cut the way the work is done - one category at a time. --}}
    <h3>Назви опублікованих товарів по розділах</h3>
    @if ($report['byCategory'] === [])
        <p class="fi-clients-muted">Опублікованих товарів немає.</p>
    @else
        <p class="fi-clients-muted">
            Скільки товарів розділу мають назву кожною мовою. Найбільше роботи — зверху.
        </p>
        <table class="fi-clients-table adm-rows" data-readiness-by-category>
            <thead>
                <tr>
                    <th>Розділ</th>
                    <th>Товарів</th>
                    @foreach ($locales as $locale => $endonym)
                        <th data-locale="{{ $locale }}">{{ $endonym }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($report['byCategory'] as $row)
                    <tr data-category="{{ $row['id'] ?? 'none' }}">
                        <td>{{ $row['label'] }}</td>
                        <td>{{ $row['total'] }}</td>
                        @foreach ($locales as $locale => $endonym)
                            <td data-cell="named-{{ $locale }}">{{ $row['named'][$locale] }} з {{ $row['total'] }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
