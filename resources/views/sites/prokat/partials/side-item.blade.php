{{-- P-451: one entry of the side catalogue; a section with sub-sections opens them (a details, no script), to any depth.
     $item: name, url, current, open, children. The branch the visitor stands in is rendered open, and his page says so (aria-current plus a mark that is not only colour, in the CSS).

     P-600 (02.11): the name is a LINK BESIDE the `<summary>`, not inside it. It was inside, and Chrome's own Issues
     panel said what that costs: «Interactive element inside of a <summary> element … will not be reliably accessible
     to keyboard or screen reader users» - seven times on one page, because the summary is itself the control that
     opens the `<details>` and a link within it gives the row two meanings at once.

     Both actions are kept, which is the whole point: the NAME goes to the section's page, the SIGN opens the
     sub-sections and does nothing else. `display: contents` on the `<details>` lets its summary and its list sit in
     the row's own grid, so the sign stands at the right of the name and the list spans the full width under it -
     the same two columns the markup drew before, without the nesting that caused the warning. --}}
@if ($item['children'] === [])
    <li><a href="{{ $item['url'] }}"{!! $item['current'] ? ' aria-current="page"' : '' !!}>{{ $item['name'] }}</a></li>
@else
    <li class="side__branch">
        <a href="{{ $item['url'] }}"{!! $item['current'] ? ' aria-current="page"' : '' !!}>{{ $item['name'] }}</a>
        <details{!! $item['open'] ? ' open' : '' !!}>
            {{-- The sign is the control now, so it carries the sentence a reader hears instead of a bare triangle. --}}
            <summary class="side__toggle" aria-label="{{ __('sites.nav.unfold', ['name' => $item['name']]) }}"></summary>
            <ul>
                @foreach ($item['children'] as $child)
                    @include('sites.prokat.partials.side-item', ['item' => $child])
                @endforeach
            </ul>
        </details>
    </li>
@endif
