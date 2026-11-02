{{-- P-451: beside the content on every page - the catalogue (a root opens its sub-sections, a details, no script) and the blog's freshest posts.
     The titles are not headings on purpose: production's outline has no such headings, and sites:snapshot:content counts them. $menu: StorefrontMenu::for(). --}}
<aside class="side">
    @if ($menu['tree'] !== [] || $menu['apart'] !== [])
        <nav class="side__catalogue" aria-label="{{ __('sites.nav.catalogue') }}">
            {{-- P-598: on a phone «Каталог» is the BUTTON that hides and shows the sections, as the live site has it
                 (`span.menu_toggle` with a hamburger inside `div.menu_header.visible-xs-block`, read 02.11).

                 Third pass (02.11): it carries NO `hidden`, and the sections carry none either. Which of the two is
                 shown is the stylesheet's answer, and a stylesheet answers before the first paint - `hidden` set by
                 a deferred script answers after it, and the owner saw the whole open catalogue flash past on every
                 fresh load. `aria-expanded` is `false` because that is the phone's first state; on a wide screen
                 the button is `display: none` and says nothing to anyone. --}}
            <button type="button" class="side__fold" aria-expanded="false" aria-controls="side-catalogue-sections{{ $menu['apart'] !== [] ? ' side-catalogue-apart' : '' }}">{{ __('sites.nav.catalogue') }}</button>
            <div class="side__title">{{ __('sites.nav.catalogue') }}</div>
            <ul id="side-catalogue-sections">
                @foreach ($menu['tree'] as $item)
                    @include('sites.prokat.partials.side-item', ['item' => $item])
                @endforeach
            </ul>
            @if ($menu['apart'] !== [])
                <ul class="side__apart" id="side-catalogue-apart">
                    @foreach ($menu['apart'] as $item)
                        <li><a href="{{ $item['url'] }}"{!! $item['current'] ? ' aria-current="page"' : '' !!}>{{ $item['name'] }}</a></li>
                    @endforeach
                </ul>
            @endif
        </nav>
    @endif
    @if ($menu['posts'] !== [])
        <nav class="side__blog" aria-label="{{ __('sites.nav.blog') }}">
            <div class="side__title">{{ __('sites.nav.blog') }}</div>
            <ul>
                @foreach ($menu['posts'] as $post)
                    <li>
                        <a href="{{ $post['href'] }}">{{ $post['title'] }}</a>
                        @if ($post['datetime'])
                            <time datetime="{{ $post['datetime'] }}">{{ $post['date'] }}</time>
                        @endif
                    </li>
                @endforeach
            </ul>
            <a class="side__all" href="{{ $menu['blog'] }}">{{ __('sites.nav.all_posts') }}</a>
        </nav>
    @endif
</aside>
{{-- P-598 (third pass), the compromise this costs, named: on a phone WITHOUT a script the sections stay behind a
     button that cannot open them. That is exactly where the live site stands (`.menubar .menu_wrapper` is
     `display: none` under 767 px and only its JS adds `.open`), and the card allows it - what cannot be had is both
     this and no flash, because the sheet draws before it can know whether a script is coming.
     A `<noscript>` block carrying a rule of its own would give the no-script page its catalogue back, and it is not
     here on purpose: ADR 0033 says the storefront's look is ONE file, and `StorefrontStylesheetTest` holds that -
     it refuses an inline sheet in any view of the storefront, this one included. Worth the owner's word. --}}
{{-- P-598: on a phone the catalogue is the legacy accordion - the «Каталог» button, one open root at a time, and the
     branch the server opened folded. The sheet hides and shows; this file sets what a sheet cannot - `open` on the
     roots - and adds the one class the button's state hangs on. --}}
<script src="/js/side-catalogue.js?v={{ filemtime(public_path('js/side-catalogue.js')) }}" defer></script>
