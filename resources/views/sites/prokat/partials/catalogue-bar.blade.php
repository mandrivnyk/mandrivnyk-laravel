{{-- P-451: the horizontal bar - the first roots of the catalogue and "..." for the rest (a details, no script). $menu: StorefrontMenu::for().
     On a phone the bar is ONE row (the first root and the dots) and the dots open all the rest; so the dots are there whenever the bar has a second root, even if nothing else
     is behind them (the modifier hides them on a wide screen, where the bar shows every root itself). --}}
@if ($menu['bar'] !== [])
    <nav class="catalogue-bar" aria-label="{{ __('sites.nav.bar') }}">
        <ul>
            @foreach ($menu['bar'] as $item)
                <li><a href="{{ $item['url'] }}"{!! $item['current'] ? ' aria-current="page"' : '' !!}>{{ $item['name'] }}</a></li>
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
