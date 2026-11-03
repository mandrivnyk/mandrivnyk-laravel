{{-- P-619: a tile of the «Популярні категорії» row. The picture is the category's OWN (P-16), never a
     placeholder of the kit; a category with none shows the tile's ground, which the stylesheet gives. --}}
<a class="sn-category" href="{{ $category['url'] }}">
    @if ($category['image'])
        <x-catalogue.picture :image="$category['image']" alt="" />
    @endif
    <span>{{ $category['name'] }}</span>
</a>
