{{-- P-619: a tile of «Готові комплекти для походу».

     We have no «kit» of our own: P-309 gave product SETS, and a set has no page to send anybody to. What we
     do have, and what reads as the design means, are the three landings of P-326 - for a hike, for a
     weekend, for a group - real pages with real addresses.

     The picture is the kit's ONE photograph, and that is the designer's own answer, not a shortcut of ours:
     his demo data gives all three tiles `hero.png`, and his stylesheet crops each one differently
     (`.sn-kit:nth-child(2) > img { object-position: 35% 40% }`, and another for the third), so the three
     read as three views of the same morning. A photograph of its own for each set is the owner's to supply;
     until then the tiles are the design's, not three dark rectangles (his review of 03.11, finding 3).

     The name is the link's text, so the picture says nothing - `alt=""` - and it is lazy: the tiles are
     below the first screen. --}}
<a class="sn-kit" href="{{ $kit['url'] }}">
    <img src="/images/solar/hero.png" alt="" width="600" height="400" loading="lazy">
    <span><strong>{{ $kit['name'] }}</strong><small>{{ __('sites.solar.look') }}</small></span>
</a>
