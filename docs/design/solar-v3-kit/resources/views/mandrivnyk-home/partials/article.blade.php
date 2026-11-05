<a class="article" href="{{ $article['url'] }}">@if(!empty($article['image']))
<div class="article-photo"><img src="{{ $article['image'] }}" alt="" width="400" height="300" loading="lazy"></div>
@else
<div class="article-photo editorial-photo scene-{{ $article['sprite'] }}"></div>
@endif<div><p class="eyebrow">{{ $article['category'] }}</p><h3>{{ $article['name'] }}</h3><p>{{ $article['detail'] }}</p><span class="text-link">Читати історію <svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-arrow"></use></svg></span></div></a>