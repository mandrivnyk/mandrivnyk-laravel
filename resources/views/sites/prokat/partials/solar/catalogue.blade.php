{{-- P-620: the side catalogue of the SOLAR theme - the same tree, the same blog and the same behaviour as
     P-451/P-598/P-600/P-602, in the shape the owner's category kit draws.

     The name of a section is a LINK BESIDE the `<summary>` and never inside it: a control within a summary
     gives the row two meanings at once, and Chrome's own Issues panel said so seven times on one page
     (P-600). The sign opens the sub-sections and does nothing else.

     $menu: StorefrontMenu::for() - tree, apart, posts, blog. --}}
<aside class="ct-sidebar" aria-label="{{ __('sites.solar.catalogue_and_blog') }}">
    @if ($menu['tree'] !== [] || $menu['apart'] !== [])
        <details class="ct-catalog" open>
            <summary>{{ __('sites.nav.catalogue') }}</summary>
            <nav aria-label="{{ __('sites.solar.catalogue_tree') }}">
                <ul>
                    @foreach ($menu['tree'] as $item)
                        @include('sites.prokat.partials.solar.catalogue-item', ['item' => $item])
                    @endforeach
                </ul>
                @if ($menu['apart'] !== [])
                    <ul>
                        @foreach ($menu['apart'] as $item)
                            @include('sites.prokat.partials.solar.catalogue-item', ['item' => $item])
                        @endforeach
                    </ul>
                @endif
            </nav>
        </details>
    @endif

    @if ($menu['posts'] !== [])
        <section class="ct-sidebar-blog">
            <h2>{{ __('sites.nav.blog') }}</h2>
            {{-- P-631: a post is read by its picture before its title. Where the owner has chosen none the
                 row is the title alone, and the block keeps its shape either way. --}}
            @foreach ($menu['posts'] as $post)
                <a href="{{ $post['href'] }}" class="ct-sidebar-post">
                    @if ($post['image'] !== null)
                        <img src="{{ $post['image'] }}" alt="" width="64" height="48" loading="lazy">
                    @endif
                    <span>{{ $post['title'] }}</span>
                </a>
            @endforeach
            <a href="{{ $menu['blog'] }}">{{ __('sites.nav.all_posts') }}</a>
        </section>
    @endif
</aside>
