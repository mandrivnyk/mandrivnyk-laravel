{{--
    docs/tasks/P-20-variants-block-layout.md, docs/tasks/P-16-product-images.md:
    the product's own photo gallery, shown **once** here — the model is
    "file belongs to the product, a variant only ever picks a subset of it"
    (P-16), so the gallery itself has no business living inside the
    "Варіанти" section's per-row image cell (P-19's version put it there via
    `CatalogueProductVariant::displayImages()`'s fallback, which repeated the
    same photos once per variant without its own set — 648 of 664 variants,
    measured 2026-09-26).

    `$product` and `$images` come from `CatalogueProductResource::form()`'s
    "Зображення" section; `$images` is `$product->images`, already
    eager-loaded by `EditCatalogueProduct::mutateFormDataBeforeFill()` — no
    query fires from this template.

    Same thumbnail treatment as the variants table: narrowest derivative
    with an original fallback (`VariantsBlockPresenter::thumbnail()`),
    capped at `VariantsBlockPresenter::GALLERY_THUMBNAIL_LIMIT` (P-22: this
    section's own limit, wider than the variant row's — see the constant's
    own docblock) with the remainder collapsed into a "ще N" count, explicit
    `width`/`height`, and `alt` from the product's own translated name
    (there is no variant here to compose in —
    `VariantsBlockPresenter::imageAlt()` is for the table's per-variant
    cell, not this section).

    Styling: resources/css/filament/rental/catalogue-variants.css
    (ADR 0019) — reuses the `__thumbs`/`__thumb`/`__thumbs-more`/`__muted`
    classes already defined for the variants table, plus its own
    `__gallery` wrapper.

    P-21 (docs/tasks/P-21-image-viewer.md): a click on any thumbnail here,
    or on "ще N", opens the full-size viewer — `image-viewer.blade.php`,
    shared with the variants table's own image cell.
--}}
<div class="fi-rental-catalogue-variants__gallery">
    @if ($images->isEmpty())
        <p class="fi-rental-catalogue-variants__group-empty">У товару немає зображень.</p>
    @else
        @php
            $alt = \App\Modules\Rental\Catalogue\VariantsBlockPresenter::productDisplayName($product);
        @endphp
        @include('filament.rental.catalogue.image-viewer', [
            'images' => $images,
            'alt' => $alt,
            'limit' => \App\Modules\Rental\Catalogue\VariantsBlockPresenter::GALLERY_THUMBNAIL_LIMIT,
        ])
    @endif
</div>
