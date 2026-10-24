{{-- P-451: one entry of the side catalogue; a section with sub-sections opens them (a details, no script), to any depth. $item: name, url, children. --}}
@if ($item['children'] === [])
    <li><a href="{{ $item['url'] }}">{{ $item['name'] }}</a></li>
@else
    <li>
        <details>
            <summary><a href="{{ $item['url'] }}">{{ $item['name'] }}</a><span class="side__toggle" aria-hidden="true"></span></summary>
            <ul>
                @foreach ($item['children'] as $child)
                    @include('sites.prokat.partials.side-item', ['item' => $child])
                @endforeach
            </ul>
        </details>
    </li>
@endif
