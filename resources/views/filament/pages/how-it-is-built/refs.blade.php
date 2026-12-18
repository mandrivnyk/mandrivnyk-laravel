{{-- pointers to documents; the title is read from the file, and a dead name says so. --}}
@if ($refs !== [])
    <p class="adm-arch-refs">
        <span class="adm-arch-refs-label">{{ __('Де вирішено:') }}</span>
        @foreach ($refs as $ref)
            <span class="adm-arch-ref" data-ref="{{ $ref['id'] }}" data-ref-found="{{ $ref['found'] ? 'yes' : 'no' }}"><code>{{ $ref['label'] }}</code> {{ $ref['title'] }}</span>
        @endforeach
    </p>
@endif
