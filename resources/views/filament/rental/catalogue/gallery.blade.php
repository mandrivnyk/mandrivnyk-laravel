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
    explicit `width`/`height`, and `alt` from the product's own translated
    name (there is no variant here to compose in —
    `VariantsBlockPresenter::imageAlt()` is for the table's per-variant
    cell, not this section).

    P-25 (docs/tasks/P-25-gallery-all-thumbs.md): this section has no
    thumbnail limit at all — `null` for `image-viewer.blade.php`'s `$limit`
    means "show everything", and there is no "ще N" here any more.
    `P-22` had given the gallery its own cap, 24, on the reasoning that 24
    is what fits one row at full width; the owner's call after seeing
    product 8's 28 photos was that a second row of thumbnails costs less
    than a click, so hiding it behind a link solved a problem the layout
    doesn't have. `VariantsBlockPresenter::GALLERY_THUMBNAIL_LIMIT` no
    longer exists as a concept, not just as a bigger number — the variant
    row's own, narrower, `VARIANT_ROW_THUMBNAIL_LIMIT` is unaffected and
    still collapses into "ще N".

    Styling: resources/css/filament/rental/catalogue-variants.css
    (ADR 0019) — reuses the `__thumbs`/`__thumb`/`__thumbs-more`/`__muted`
    classes already defined for the variants table, plus its own
    `__gallery` wrapper.

    P-21 (docs/tasks/P-21-image-viewer.md): a click on any thumbnail here,
    or on "ще N", opens the full-size viewer — `image-viewer.blade.php`,
    shared with the variants table's own image cell.

    P-28 (docs/tasks/P-28-gallery-editing.md): this is the one place
    `image-viewer.blade.php` is included with `editable => true` — the
    variants table's own copy (`variants-group.blade.php`) stays read-only,
    per that card's own boundary. The five actions
    (upload/replace/remove/reorder/assign) are Filament actions and one
    plain Livewire method on `EditCatalogueProduct`
    (`App\Modules\Rental\Filament\Support\ManagesProductGallery`); the
    writes themselves go through `App\Modules\Rental\Images\GalleryEditor`.
    "Завантажити фото" is shown even with zero photos — adding the first
    photo is exactly the "У товару немає зображень." state this card exists
    to fix.
--}}
<div class="fi-rental-catalogue-variants__gallery">
    <div class="fi-rental-catalogue-gallery__toolbar">
        <button
            type="button"
            class="fi-rental-catalogue-gallery__button"
            wire:click="mountAction('uploadImages')"
        >Завантажити фото</button>
    </div>

    @if ($images->isEmpty())
        <p class="fi-rental-catalogue-variants__group-empty">У товару немає зображень.</p>
    @else
        @php
            $alt = \App\Modules\Rental\Catalogue\VariantsBlockPresenter::productDisplayName($product);
        @endphp
        @include('filament.rental.catalogue.image-viewer', [
            'images' => $images,
            'alt' => $alt,
            'limit' => null,
            'editable' => true,
            'hasVariants' => $product->variants->isNotEmpty(),
            'variantLabels' => \App\Modules\Rental\Catalogue\VariantsBlockPresenter::variantLabels($product->variants),
        ])
    @endif
</div>
