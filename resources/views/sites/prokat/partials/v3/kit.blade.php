{{-- P-629: a tile of «Готові комплекти для походу» - one of the three landings of P-326, which are real
     pages with real addresses (we have no «kit» of our own: a product SET has no page to send anybody to).

     The picture is the kit's own editorial one, cropped differently per tile by its stylesheet; the caption
     is the landing's own second line, which the shop wrote. The kit's `kit-tag` is not printed: a word like
     «ДЛЯ ДВОХ» over a landing is a label nobody has written. --}}
<a class="kit" href="{{ $kit['url'] }}">
    @php($scene = 'scene-'.($loop->index % 3))
    <span class="editorial-photo {{ $scene }}" aria-hidden="true"></span>
    <div class="kit-copy">
        <div>
            <h3>{{ $kit['name'] }}</h3>
            @if (($kit['caption'] ?? null) !== null)<p>{{ $kit['caption'] }}</p>@endif
        </div>
        <span class="circle-arrow"><svg class="icon" aria-hidden="true"><use href="/images/solar/v3/icons.svg#mn-arrow"></use></svg></span>
    </div>
</a>
