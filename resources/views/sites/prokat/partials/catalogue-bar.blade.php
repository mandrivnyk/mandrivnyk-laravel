{{-- P-451: the horizontal bar - the first roots of the catalogue and "..." for the rest (a details, no script). $menu: StorefrontMenu::for().
     On a phone the bar is ONE row (the first root and the dots) and the dots open all the rest; so the dots are there whenever the bar has a second root, even if nothing else
     is behind them (the modifier hides them on a wide screen, where the bar shows every root itself). --}}
@if ($menu['bar'] !== [])
    <nav class="catalogue-bar" aria-label="{{ __('sites.nav.bar') }}">
        <ul>
            @foreach ($menu['bar'] as $item)
                {{-- P-582: a cell with sub-sections carries them as a list of its own - the submenu legacy opens on hover.
                     The data is the menu's own (StorefrontMenu already reads the whole tree for the side catalogue, one query
                     for both), so nothing here asks the database and nothing is invented. Opening is CSS: hover on a wide
                     screen, `:focus-within` for the keyboard, and on a phone the list simply stands under the cell when the
                     dots are open. The cell itself stays one link, so a tap never has to be spent on opening anything. --}}
                <li @class(['catalogue-bar__has-sub' => $item['children'] !== []])>
                    <a href="{{ $item['url'] }}"{!! $item['current'] ? ' aria-current="page"' : '' !!}>{{ $item['name'] }}</a>
                    @if ($item['children'] !== [])
                        <ul class="catalogue-bar__sub">
                            @foreach ($item['children'] as $child)
                                <li><a href="{{ $child['url'] }}"{!! $child['current'] ? ' aria-current="page"' : '' !!}>{{ $child['name'] }}</a></li>
                            @endforeach
                        </ul>
                    @endif
                </li>
            @endforeach
            @if ($menu['more'] !== [] || count($menu['bar']) > 1)
                <li class="catalogue-bar__more{{ $menu['more'] === [] ? ' catalogue-bar__more--phone-only' : '' }}">
                    <details>
                        <summary aria-label="{{ __('sites.nav.more_label') }}">…</summary>
                        <ul>
                            @foreach ($menu['more'] as $item)
                                <li><a href="{{ $item['url'] }}"{!! $item['current'] ? ' aria-current="page"' : '' !!}>{{ $item['name'] }}</a></li>
                            @endforeach
                        </ul>
                    </details>
                </li>
            @endif
        </ul>
    </nav>
@endif
