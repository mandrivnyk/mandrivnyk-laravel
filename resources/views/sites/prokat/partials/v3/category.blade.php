{{-- P-629: a tile of «Популярні категорії». The picture is the category's own (P-462 brings them), and the
     line under the name is its own summary where the shop has written one - never a sentence made up here.
     A category with no picture shows the tile's own ground, not the kit's demo sprite. --}}
<a class="category" href="{{ $category['url'] }}">
    <div class="category-photo">
        @if ($category['image'])
            <x-catalogue.picture :image="$category['image']" alt="" />
        @endif
    </div>
    {{-- P-634 (the owner, 07.11): no arrow on a tile. The whole tile is the link, and a sign saying «this
         leads somewhere» on something that is nothing but a way somewhere says nothing. --}}
    <div class="category-title">
        <h3>{{ $category['name'] }}</h3>
    </div>
    @if (($category['detail'] ?? null) !== null)<p>{{ $category['detail'] }}</p>@endif
</a>
