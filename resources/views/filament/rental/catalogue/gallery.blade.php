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
    capped at `VariantsBlockPresenter::THUMBNAIL_LIMIT` with the remainder
    collapsed into a "ще N" count, explicit `width`/`height`, and `alt` from
    the product's own translated name (there is no variant here to compose
    in — `VariantsBlockPresenter::imageAlt()` is for the table's per-variant
    cell, not this section).

    Styling: resources/css/filament/rental/catalogue-variants.css
    (ADR 0019) — reuses the `__thumbs`/`__thumb`/`__thumbs-more`/`__muted`
    classes already defined for the variants table, plus its own
    `__gallery` wrapper.
--}}
<div class="fi-rental-catalogue-variants__gallery">
    @if ($images->isEmpty())
        <p class="fi-rental-catalogue-variants__group-empty">У товару немає зображень.</p>
    @else
        @php
            $alt = \App\Modules\Rental\Catalogue\VariantsBlockPresenter::productDisplayName($product);
            $visibleImages = $images->take(\App\Modules\Rental\Catalogue\VariantsBlockPresenter::THUMBNAIL_LIMIT);
            $hiddenImagesCount = $images->count() - $visibleImages->count();
        @endphp
        <div class="fi-rental-catalogue-variants__thumbs">
            @foreach ($visibleImages as $image)
                @php
                    $thumb = \App\Modules\Rental\Catalogue\VariantsBlockPresenter::thumbnail($image);
                @endphp
                <img
                    src="{{ $thumb['src'] }}"
                    alt="{{ $alt }}"
                    @if($thumb['width'] !== null) width="{{ $thumb['width'] }}" @endif
                    @if($thumb['height'] !== null) height="{{ $thumb['height'] }}" @endif
                    class="fi-rental-catalogue-variants__thumb"
                    loading="lazy"
                >
            @endforeach
            @if ($hiddenImagesCount > 0)
                <span class="fi-rental-catalogue-variants__thumbs-more">ще {{ $hiddenImagesCount }}</span>
            @endif
        </div>
    @endif
</div>
