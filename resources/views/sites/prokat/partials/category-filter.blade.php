{{-- P-621: the SAME filter, wearing the owner's theme. The kit draws a filter of its own - groups of
     checkboxes, a weight range, «Показати» and «Скинути» - and ours already is that, with more: a unit
     beside the range, the count of what is picked, and P-560's rule that it is ALWAYS closed. The kit opens
     it; the owner measured why it should not be (the open form filled the screen and the result lay under
     it), so the theme's classes are put ON our markup and its behaviour is untouched.

     P-460: the filter of a category. A plain GET form behind a <details>: it narrows on the server, works without a script, and the address says what is picked.
     $filter: facets (code, name, kind choice|flag|range, unit, values [key, text, checked], min, max, from, to, open), active, count, action (the base address of the category).
     P-560 (owner, 2026-10-29): CLOSED ALWAYS, also after "Show" and also when nothing is left. P-460 opened it when something was picked, so that the
     visitor saw what he had picked; but the browser stands at the top after the GET, the open form filled the screen, and the result lay below it. The
     "picked N" badge in the summary now says what the open form used to. A picked group is still open (ticked, filled) when the visitor opens the filter by hand.
     data-filter-applied is the hook of /js/category-filter.js, which scrolls to the bar; without the script the page is the same, only not scrolled. --}}
<details class="filter ct-filter" id="filter"{{ $filter['active'] ? ' data-filter-applied' : '' }}>
    <summary>{{ __('sites.filter.title') }}@if ($filter['count'] > 0) <span class="filter-picked">{{ __('sites.filter.picked', ['count' => $filter['count']]) }}</span>@endif</summary>
    <form class="filter-form" method="get" action="{{ $filter['action'] }}" data-filter-form>
        <div class="filter-groups ct-filter-grid">
            @foreach ($filter['facets'] as $facet)
                <fieldset class="filter-group" data-filter="{{ $facet['code'] }}">
                    <legend>{{ $facet['name'] }}</legend>
                    @if ($facet['kind'] === 'range')
                        <div class="filter-range ct-weight">
                            <label>{{ __('sites.filter.from') }} <input type="text" inputmode="decimal" name="{{ $facet['code'] }}[min]" value="{{ $facet['from'] }}" placeholder="{{ $facet['min'] }}"></label>
                            <label>{{ __('sites.filter.to') }} <input type="text" inputmode="decimal" name="{{ $facet['code'] }}[max]" value="{{ $facet['to'] }}" placeholder="{{ $facet['max'] }}"></label>
                            @if ($facet['unit'])
                                <span class="filter-unit">{{ \Illuminate\Support\Facades\Lang::has('sites.filter.units.'.$facet['unit']) ? __('sites.filter.units.'.$facet['unit']) : $facet['unit'] }}</span>
                            @endif
                        </div>
                    @elseif ($facet['kind'] === 'flag')
                        <label class="filter-option ct-choice"><input type="radio" name="{{ $facet['code'] }}" value="" @checked(! collect($facet['values'])->contains('checked', true))> {{ __('sites.filter.any') }}</label>
                        @foreach ($facet['values'] as $value)
                            <label class="filter-option ct-choice"><input type="radio" name="{{ $facet['code'] }}" value="{{ $value['key'] }}" @checked($value['checked'])> {{ $value['text'] }}</label>
                        @endforeach
                    @else
                        @foreach ($facet['values'] as $value)
                            <label class="filter-option ct-choice"><input type="checkbox" name="{{ $facet['code'] }}[]" value="{{ $value['key'] }}" @checked($value['checked'])> {{ $value['text'] }}</label>
                        @endforeach
                    @endif
                </fieldset>
            @endforeach
        </div>
        {{-- P-621: the one place a script may say something about this form - «from» greater than «to».
             The words are the markup's, and the server checks the same thing again whatever happens here. --}}
        <p class="ct-filter-error" data-filter-error role="alert" data-word="{{ __('sites.filter.from_above_to') }}"></p>
        <div class="filter-buttons ct-filter-actions">
            <button type="submit">{{ __('sites.filter.apply') }}</button>
            <a href="{{ $filter['action'] }}" class="filter-reset">{{ __('sites.filter.reset') }}</a>
        </div>
    </form>
</details>
@if ($filter['active'])
    <script src="/js/category-filter.js?v={{ filemtime(public_path('js/category-filter.js')) }}" defer></script>
@endif
