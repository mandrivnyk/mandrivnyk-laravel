{{-- P-451: beside the content on every page - the catalogue (a root opens its sub-sections, a details, no script) and the blog's freshest posts.
     The titles are not headings on purpose: production's outline has no such headings, and sites:snapshot:content counts them. $menu: StorefrontMenu::for(). --}}
<aside class="side">
    @if ($menu['tree'] !== [] || $menu['apart'] !== [])
        <nav class="side__catalogue" aria-label="{{ __('sites.nav.catalogue') }}">
            <div class="side__title">{{ __('sites.nav.catalogue') }}</div>
            <ul>
                @foreach ($menu['tree'] as $item)
                    @include('sites.prokat.partials.side-item', ['item' => $item])
                @endforeach
            </ul>
            @if ($menu['apart'] !== [])
                <ul class="side__apart">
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
{{-- P-598: on a phone the roots of the catalogue are folded, as the live site has them. The one thing a stylesheet
     cannot do: `open` is an attribute, and the branch the visitor stands in is opened by the server (P-451). Without
     this file the page is what it was - open on every width. --}}
<script src="/js/side-catalogue.js?v={{ filemtime(public_path('js/side-catalogue.js')) }}" defer></script>
