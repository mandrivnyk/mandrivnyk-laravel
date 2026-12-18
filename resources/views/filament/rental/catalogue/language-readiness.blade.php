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
        ['products', 'active', __('Активні товари (опубліковані)')],
        ['products', 'inactive', __('Неопубліковані товари: окремо, не змішано з активними')],
        ['categories', 'active', __('Активні категорії')],
        ['categories', 'inactive', __('Неактивні категорії')],
    ];
@endphp
<div data-language-readiness>
    @foreach ($sections as [$kind, $state, $title])
        @php($group = $report[$kind][$state])
        <h3>{{ $title }}: {{ $group['total'] }}</h3>
        <table class="fi-clients-table adm-rows" data-readiness-group="{{ $kind }}-{{ $state }}">
            <thead>
                <tr>
                    <th>{{ __('Чого бракує') }}</th>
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
            <p class="fi-clients-muted">{{ __('Без назви поіменно:') }}</p>
            <ul data-nameless="{{ $kind }}-{{ $state }}">
                @foreach ($group['nameless'] as $row)
                    <li>
                        {{ $kind === 'products' ? __('товар') : __('категорія') }} {{ $row['legacy_id'] ?? '#'.$row['id'] }}
                        ({{ $row['slug'] }}):
                        {{-- P-675: the endonym stands APART from the sentence, it is not declined into it.
                             «без російської назви» became «без Русский назви» the moment the word came from
                             the list of languages instead of the view - a screenshot said so. --}}
                        {{ __('немає назви — :v1', ['v1' => collect($row['locales'])->map(fn ($l) => $locales[$l] ?? $l)->implode(', ')]) }}
                    </li>
                @endforeach
            </ul>
        @endif
    @endforeach

    {{-- P-675: the same counting, cut the way the work is done - one category at a time. --}}
    <h3>{{ __('Назви опублікованих товарів по розділах') }}</h3>
    @if ($report['byCategory'] === [])
        <p class="fi-clients-muted">{{ __('Опублікованих товарів немає.') }}</p>
    @else
        <p class="fi-clients-muted">
            {{ __('Скільки товарів розділу мають назву кожною мовою. Найбільше роботи — зверху.') }}
        </p>
        <table class="fi-clients-table adm-rows" data-readiness-by-category>
            <thead>
                <tr>
                    <th>{{ __('Розділ') }}</th>
                    <th>{{ __('Товарів') }}</th>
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
                            <td data-cell="named-{{ $locale }}">{{ __(':v1 з :v2', ['v1' => $row['named'][$locale], 'v2' => $row['total']]) }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
