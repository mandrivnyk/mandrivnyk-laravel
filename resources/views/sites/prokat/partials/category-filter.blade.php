{{-- P-460: the filter of a category. A plain GET form behind a <details>: it narrows on the server, works without a script, and the address says what is picked.
     $filter: facets (code, name, kind choice|flag|range, unit, values [key, text, checked], min, max, from, to, open), active, count, action (the base address of the category).
     Closed at first, open when something is picked or nothing is left, so a phone's first screen pays for one line. A picked group stays open. --}}
<details class="filter" id="filter"{{ $filter['active'] ? ' open' : '' }}>
    <summary>{{ __('sites.filter.title') }}@if ($filter['count'] > 0) <span class="filter-picked">{{ __('sites.filter.picked', ['count' => $filter['count']]) }}</span>@endif</summary>
    <form class="filter-form" method="get" action="{{ $filter['action'] }}">
        <div class="filter-groups">
            @foreach ($filter['facets'] as $facet)
                <fieldset class="filter-group" data-filter="{{ $facet['code'] }}">
                    <legend>{{ $facet['name'] }}</legend>
                    @if ($facet['kind'] === 'range')
                        <div class="filter-range">
                            <label>{{ __('sites.filter.from') }} <input type="text" inputmode="decimal" name="{{ $facet['code'] }}[min]" value="{{ $facet['from'] }}" placeholder="{{ $facet['min'] }}"></label>
                            <label>{{ __('sites.filter.to') }} <input type="text" inputmode="decimal" name="{{ $facet['code'] }}[max]" value="{{ $facet['to'] }}" placeholder="{{ $facet['max'] }}"></label>
                            @if ($facet['unit'])
                                <span class="filter-unit">{{ \Illuminate\Support\Facades\Lang::has('sites.filter.units.'.$facet['unit']) ? __('sites.filter.units.'.$facet['unit']) : $facet['unit'] }}</span>
                            @endif
                        </div>
                    @elseif ($facet['kind'] === 'flag')
                        <label class="filter-option"><input type="radio" name="{{ $facet['code'] }}" value="" @checked(! collect($facet['values'])->contains('checked', true))> {{ __('sites.filter.any') }}</label>
                        @foreach ($facet['values'] as $value)
                            <label class="filter-option"><input type="radio" name="{{ $facet['code'] }}" value="{{ $value['key'] }}" @checked($value['checked'])> {{ $value['text'] }}</label>
                        @endforeach
                    @else
                        @foreach ($facet['values'] as $value)
                            <label class="filter-option"><input type="checkbox" name="{{ $facet['code'] }}[]" value="{{ $value['key'] }}" @checked($value['checked'])> {{ $value['text'] }}</label>
                        @endforeach
                    @endif
                </fieldset>
            @endforeach
        </div>
        <div class="filter-buttons">
            <button type="submit">{{ __('sites.filter.apply') }}</button>
            <a href="{{ $filter['action'] }}" class="filter-reset">{{ __('sites.filter.reset') }}</a>
        </div>
    </form>
</details>
