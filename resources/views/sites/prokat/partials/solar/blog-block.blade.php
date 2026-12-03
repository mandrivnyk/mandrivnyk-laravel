{{-- P-644 (the owner, 08.11): the blog block, taken out of the side catalogue so it can stand where he
     wants it - under the list of products on a category page. One markup, two places: the sidebar includes
     it where it still belongs, and the category page includes it below the products instead.

     $menu: StorefrontMenu::for() - posts, blog. --}}
@if ($menu['posts'] !== [])
    <section class="ct-sidebar-blog">
        <h2>{{ __('sites.nav.blog') }}</h2>
        {{-- P-631: a post is read by its picture before its title. Where the owner has chosen none the
             row is the title alone, and the block keeps its shape either way. --}}
        @foreach ($menu['posts'] as $post)
            <a href="{{ $post['href'] }}" class="ct-sidebar-post">
                @if ($post['image'] !== null)
                    <img src="{{ $post['image'] }}" alt="" width="96" height="72" loading="lazy">
                @endif
                <span>{{ $post['title'] }}</span>
            </a>
        @endforeach
        <a href="{{ $menu['blog'] }}">{{ __('sites.nav.all_posts') }}</a>
    </section>
@endif
