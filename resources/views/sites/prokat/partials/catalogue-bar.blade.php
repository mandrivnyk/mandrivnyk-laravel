{{-- P-451: the horizontal bar - the first roots of the catalogue and "..." for the rest (a details, no script). $menu: StorefrontMenu::for(). --}}
@if ($menu['bar'] !== [])
    <nav class="catalogue-bar" aria-label="{{ __('sites.nav.bar') }}">
        <ul>
            @foreach ($menu['bar'] as $item)
                <li><a href="{{ $item['url'] }}">{{ $item['name'] }}</a></li>
            @endforeach
            @if ($menu['more'] !== [])
                <li class="catalogue-bar__more">
                    <details>
                        <summary aria-label="{{ __('sites.nav.more_label') }}">…</summary>
                        <ul>
                            @foreach ($menu['more'] as $item)
                                <li><a href="{{ $item['url'] }}">{{ $item['name'] }}</a></li>
                            @endforeach
                        </ul>
                    </details>
                </li>
            @endif
        </ul>
    </nav>
@endif
