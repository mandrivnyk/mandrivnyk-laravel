{{-- P-657, ADR 0034: the storefront's look is a SET of plain files, one <link> each, versioned by the file's
     own time. No build, no @import - the browser fetches five small files and the cascade is THIS order.

     The order is not a preference. `storefront-nav.css` overrides `body` and `html` of `storefront.css` at
     equal weight (the room the bottom bar needs), and the whole of `storefront-solar.css` overrides the four
     above it at equal weight, because a design kit dresses markup they have already dressed. Reorder this
     list and the pages keep almost all of their look - which is why the order is measured in Chrome
     (tests/Browser/StorefrontStylesheetSetTest), not left to whoever reads this.

     One place for all three frames: app, solar and v3 all include this partial, so a file added to the set
     is added once. --}}
@foreach (['storefront.css', 'storefront-catalogue.css', 'storefront-cart.css', 'storefront-nav.css', 'storefront-solar.css'] as $sheet)
    <link rel="stylesheet" href="/css/{{ $sheet }}?v={{ filemtime(public_path('css/'.$sheet)) }}">
@endforeach
