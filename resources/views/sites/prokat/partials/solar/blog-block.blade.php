{{-- P-644 (the owner, 08.11): the blog block, taken out of the side catalogue so it can stand where he
     wants it - under the list of products on a category page. One markup, two places: the sidebar includes
     it where it still belongs, and the category page includes it below the products instead.

     $menu: StorefrontMenu::for() - posts, blog. --}}
@if ($menu['posts'] !== [])
    <section class="ct-sidebar-blog">
        <h2>{{ __('sites.nav.blog') }}</h2>
        {{-- P-631: a post is read by its picture before its title. Where the owner has chosen none the
             row is the title alone, and the block keeps its shape either way.

             P-653 (the owner, 03.12): the picture takes the WHOLE width of the block and the title stands
             under it - a card, not a row with a thumbnail beside it. The intrinsic size here is 400x300:
             not a size anything is drawn at (the stylesheet gives the picture 100% and a 4:3 box), but the
             RATIO the browser reserves before the file arrives, so the title does not jump when it does. --}}
        @foreach ($menu['posts'] as $post)
            <a href="{{ $post['href'] }}" class="ct-sidebar-post">
                @if ($post['image'] !== null)
                    <img src="{{ $post['image'] }}" alt="" width="400" height="300" loading="lazy">
                @endif
                <span>{{ $post['title'] }}</span>
            </a>
        @endforeach
        <a href="{{ $menu['blog'] }}">{{ __('sites.nav.all_posts') }}</a>
    </section>
@endif
