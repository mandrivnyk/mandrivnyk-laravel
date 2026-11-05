<a class="category" href="{{ $category['url'] }}"><div class="category-photo">
@if(!empty($category['image']))
<img src="{{ $category['image'] }}" alt="" width="320" height="260" loading="lazy">
@else
<span class="gear-sprite gear-{{ $category['sprite'] }}" aria-hidden="true"></span>
@endif
</div><div class="category-title"><h3>{{ $category['name'] }}</h3><svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-arrow"></use></svg></div><p>{{ $category['detail'] }}</p></a>