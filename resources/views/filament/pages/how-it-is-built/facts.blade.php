{{-- facts of a layer or a boundary. Every value is read, and its source is printed beside it. No number is typed in this file. --}}
@if ($facts !== [])
    <ul class="adm-arch-facts">
        @foreach ($facts as $fact)
            <li class="adm-arch-fact" data-fact="{{ $fact['key'] }}">
                <span class="adm-arch-fact-label">{{ $fact['label'] }}</span>
                <strong class="adm-arch-fact-value" data-fact-value>{{ $fact['value'] }}</strong>
                <span class="adm-arch-fact-source">{{ __('прочитано з: :source', ['source' => $fact['source']]) }}</span>
            </li>
        @endforeach
    </ul>
@endif
