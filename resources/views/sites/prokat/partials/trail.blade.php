{{-- P-458: where the visitor stands - home and the categories above. $crumbs: CatalogueJsonLd::crumbs(), the very list the
     BreadcrumbList is made from. On a phone only the link one level up is shown (css), so the trail takes one short row.

     P-651 (the owner, 03.12): the page ITSELF is no longer among the visible crumbs. It carried no link, it stood
     directly above an H1 saying the same words, and the two read as one name printed twice. The structured data is
     NOT touched: `CatalogueJsonLd` builds the BreadcrumbList from this same list on its own, and there the page is
     still the last item - as on production, and as Google wants it. So the chain a crawler reads stays whole, and
     only the eye is spared the repeat. --}}
<nav class="trail" aria-label="{{ __('sites.nav.trail') }}">
    <ol>
        @foreach ($crumbs as $crumb)
            @continue($crumb['url'] === null)
            <li><a href="{{ $crumb['url'] }}"@if ($loop->remaining === 1) title="{{ __('sites.nav.up') }}"@endif>{{ $crumb['name'] }}</a></li>
        @endforeach
    </ol>
</nav>
