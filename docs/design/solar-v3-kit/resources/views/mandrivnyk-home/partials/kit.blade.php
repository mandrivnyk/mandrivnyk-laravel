<a class="kit" href="{{ $kit['url'] }}">@if(!empty($kit['image']))
<img class="kit-custom-image" src="{{ $kit['image'] }}" alt="" width="600" height="420" loading="lazy">
@else
<span class="editorial-photo scene-{{ $kit['sprite'] }}" aria-hidden="true"></span>
@endif<span class="kit-tag">{{ $kit['tag'] }}</span><div class="kit-copy"><div><h3>{{ $kit['name'] }}</h3><p>{{ $kit['caption'] }}</p></div><span class="circle-arrow"><svg class="icon" aria-hidden="true"><use href="{{ asset('vendor/mandrivnyk-home/icons.svg') }}#mn-arrow"></use></svg></span></div></a>