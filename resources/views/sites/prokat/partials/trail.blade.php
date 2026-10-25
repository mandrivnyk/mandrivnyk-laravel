{{-- P-458: where the visitor stands - home, the categories above, the page itself (no link: it is the one being read; the title under the trail
     says it again, but the structured data lists it, and the two must match link for link). $crumbs: CatalogueJsonLd::crumbs(), the very list the
     BreadcrumbList is made from. On a phone only the link one level up is shown (css), so the trail takes one short row. --}}
<nav class="trail" aria-label="{{ __('sites.nav.trail') }}">
    <ol>
        @foreach ($crumbs as $crumb)
            @if ($crumb['url'] === null)
                <li aria-current="page">{{ $crumb['name'] }}</li>
            @else
                <li><a href="{{ $crumb['url'] }}"@if ($loop->remaining === 1) title="{{ __('sites.nav.up') }}"@endif>{{ $crumb['name'] }}</a></li>
            @endif
        @endforeach
    </ol>
</nav>
