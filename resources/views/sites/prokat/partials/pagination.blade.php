@if ($links !== [])
    <nav aria-label="pages">
        <ul class="pagination">
            @foreach ($links as $link)
                @if ($link['url'] === null)
                    <li><span>{{ $link['label'] }}</span></li>
                @else
                    <li{!! $link['selected'] ? ' class="selected"' : '' !!}><a href="{{ $link['url'] }}">{{ $link['label'] }}</a></li>
                @endif
            @endforeach
        </ul>
    </nav>
@endif
