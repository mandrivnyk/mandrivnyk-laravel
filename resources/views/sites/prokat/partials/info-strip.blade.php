{{-- P-583: the thin strip of information pages above the header, as the live site carries it (`#topnav`, theme supreme).
     The SET and its order are config's, resolved to this language's own slugs by InfoPages - the footer's column (P-584)
     reads the same list, so the two cannot drift apart. A hidden page, or one with no translation in this language,
     is simply absent (its address does not exist either, P-312).
     No language switch here on purpose: the header already has the one, and two switches on one screen is the plainest
     way to make a visitor doubt which one counts (the card says: one main, not two different ones).
     Where it goes on a phone: nowhere - legacy hides this strip at `hidden-xs`, and the footer keeps every one of these
     links reachable there. --}}
@php($infoPages = \App\Modules\Sites\Support\InfoPages::links(app()->getLocale()))
@if ($infoPages !== [])
    <nav class="info-strip" aria-label="{{ __('sites.nav.info') }}">
        <ul>
            @foreach ($infoPages as $page)
                <li><a href="{{ $page['url'] }}"{!! request()->path() === trim($page['url'], '/') ? ' aria-current="page"' : '' !!}>{{ $page['name'] }}</a></li>
            @endforeach
        </ul>
    </nav>
@endif
