{{-- P-620: one entry of the side catalogue in the SOLAR theme. $item: name, url, current, open, children.

     The shape is the storefront's own (P-600) and not the kit's: the NAME is a link BESIDE the `<details>`,
     never inside its `<summary>`. A control within a summary gives the row two meanings at once, and
     Chrome's own Issues panel said so seven times on one page. The sign opens the sub-sections and does
     nothing else; the kit draws the name inside the summary, which would put that warning back and say the
     name twice over. --}}
{{-- P-620 (the owner's review of 04.11): the catalogue says the SHORT name of a section where the shop has
     typed one («Намети» for «Прокат наметів»), because his mockup's tree is short names and ours was a column
     of «Прокат …». It is a word of the shop, typed in the admin, not a prefix cut off the full name: «Прокат
     наметів» without its first word is «наметів», which is not what anybody calls them. Where none is typed
     the full name stands, and everywhere else on the site - the bar, the breadcrumbs, the heading - the full
     name stands whatever is typed here. --}}
@php($label = $item['short'] ?? $item['name'])
@if ($item['children'] === [])
    <li><a href="{{ $item['url'] }}"{!! $item['current'] ? ' aria-current="page" class="ct-active"' : '' !!}>{{ $label }}</a></li>
@else
    <li>
        <a href="{{ $item['url'] }}"{!! $item['current'] ? ' aria-current="page" class="ct-active"' : '' !!}>{{ $label }}</a>
        <details{!! $item['open'] ? ' open' : '' !!}>
            <summary aria-label="{{ __('sites.nav.unfold', ['name' => $label]) }}"></summary>
            <ul class="ct-subnav">
                @foreach ($item['children'] as $child)
                    @include('sites.prokat.partials.solar.catalogue-item', ['item' => $child])
                @endforeach
            </ul>
        </details>
    </li>
@endif
