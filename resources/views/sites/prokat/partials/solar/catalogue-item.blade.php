{{-- P-620: one entry of the side catalogue in the SOLAR theme. $item: name, url, current, open, children.

     The shape is the storefront's own (P-600) and not the kit's: the NAME is a link BESIDE the `<details>`,
     never inside its `<summary>`. A control within a summary gives the row two meanings at once, and
     Chrome's own Issues panel said so seven times on one page. The sign opens the sub-sections and does
     nothing else; the kit draws the name inside the summary, which would put that warning back and say the
     name twice over. --}}
@if ($item['children'] === [])
    <li><a href="{{ $item['url'] }}"{!! $item['current'] ? ' aria-current="page" class="ct-active"' : '' !!}>{{ $item['name'] }}</a></li>
@else
    <li>
        <a href="{{ $item['url'] }}"{!! $item['current'] ? ' aria-current="page" class="ct-active"' : '' !!}>{{ $item['name'] }}</a>
        <details{!! $item['open'] ? ' open' : '' !!}>
            <summary aria-label="{{ __('sites.nav.unfold', ['name' => $item['name']]) }}"></summary>
            <ul class="ct-subnav">
                @foreach ($item['children'] as $child)
                    @include('sites.prokat.partials.solar.catalogue-item', ['item' => $child])
                @endforeach
            </ul>
        </details>
    </li>
@endif
