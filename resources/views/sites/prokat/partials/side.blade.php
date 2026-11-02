{{-- P-451: beside the content on every page - the catalogue (a root opens its sub-sections, a details, no script) and the blog's freshest posts.
     The titles are not headings on purpose: production's outline has no such headings, and sites:snapshot:content counts them. $menu: StorefrontMenu::for(). --}}
<aside class="side">
    @if ($menu['tree'] !== [] || $menu['apart'] !== [])
        <nav class="side__catalogue" aria-label="{{ __('sites.nav.catalogue') }}">
            {{-- P-598: on a phone «Каталог» is the BUTTON that hides and shows the sections, as the live site has it
                 (`span.menu_toggle` with a hamburger inside `div.menu_header.visible-xs-block`, read 02.11). It is
                 printed `hidden`: a page whose script never ran keeps the catalogue it always had, open under its own
                 title, and side-catalogue.js shows the button only where it does something. --}}
            <button type="button" class="side__fold" aria-expanded="true" aria-controls="side-catalogue-sections{{ $menu['apart'] !== [] ? ' side-catalogue-apart' : '' }}" hidden>{{ __('sites.nav.catalogue') }}</button>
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
{{-- P-598: on a phone the catalogue is the legacy accordion - the «Каталог» button, one open root at a time, and the
     branch the server opened folded. All three are things a stylesheet cannot do: `open` is an attribute, and so is
     `hidden`. Without this file the page is what it was - the sections open under their title, on every width. --}}
<script src="/js/side-catalogue.js?v={{ filemtime(public_path('js/side-catalogue.js')) }}" defer></script>
