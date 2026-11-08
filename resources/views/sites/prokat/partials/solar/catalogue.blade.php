{{-- P-620: the side catalogue of the SOLAR theme - the same tree, the same blog and the same behaviour as
     P-451/P-598/P-600/P-602, in the shape the owner's category kit draws.

     The name of a section is a LINK BESIDE the `<summary>` and never inside it: a control within a summary
     gives the row two meanings at once, and Chrome's own Issues panel said so seven times on one page
     (P-600). The sign opens the sub-sections and does nothing else.

     $menu: StorefrontMenu::for() - tree, apart, posts, blog. --}}
@php($withBlog = $withBlog ?? true)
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

    {{-- P-644 (the owner, 08.11): on a CATEGORY page the blog stands under the list of products, not in
         this column; the page says so by passing `withBlog => false`. Everywhere else this partial is used
         the column is as it was, and the markup of the block itself lives in one file either way. --}}
    @if ($withBlog)
        @include('sites.prokat.partials.solar.blog-block', ['menu' => $menu])
    @endif
</aside>
