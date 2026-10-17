{{-- P-326: one category on the home page. $category: name, url, image (CatalogueCategoryImage or null). --}}
<li>
    <a href="{{ $category['url'] }}">
        @if ($category['image'])
            <x-catalogue.picture :image="$category['image']" :alt="$category['name']" />
        @endif
        <span>{{ $category['name'] }}</span>
    </a>
</li>
