{{-- P-451: one entry of the side catalogue; a section with sub-sections opens them (a details, no script), to any depth.
     $item: name, url, current, open, children. The branch the visitor stands in is rendered open, and his page says so (aria-current plus a mark that is not only colour, in the CSS). --}}
@if ($item['children'] === [])
    <li><a href="{{ $item['url'] }}"{!! $item['current'] ? ' aria-current="page"' : '' !!}>{{ $item['name'] }}</a></li>
@else
    <li>
        <details{!! $item['open'] ? ' open' : '' !!}>
            <summary><a href="{{ $item['url'] }}"{!! $item['current'] ? ' aria-current="page"' : '' !!}>{{ $item['name'] }}</a><span class="side__toggle" aria-hidden="true"></span></summary>
            <ul>
                @foreach ($item['children'] as $child)
                    @include('sites.prokat.partials.side-item', ['item' => $child])
                @endforeach
            </ul>
        </details>
    </li>
@endif
