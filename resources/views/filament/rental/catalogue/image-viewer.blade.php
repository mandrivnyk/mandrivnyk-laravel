{{--
    docs/tasks/P-21-image-viewer.md: click-to-enlarge, shared by the two
    places a gallery's thumbnails are drawn — `gallery.blade.php` (the
    product's own gallery, once per product) and `variants-group.blade.php`
    (a variant's own picks, per row). Each `@include` of this partial gets
    its own `x-data` scope, so ←/→ paging never leaves the gallery it was
    opened from — two galleries on the same page never share state.

    Expects `$images` (a `Collection<CatalogueImage>`, already eager-loaded
    by the caller — no query fires here), `$alt` (the caption string the
    caller already computed for its thumbnails: `productDisplayName()` for
    the gallery section, `imageAlt()` for a variant's row), and `$limit`
    (P-22, docs/tasks/P-22-gallery-full-width.md: how many thumbnails this
    call draws before collapsing the rest into "ще N" — the caller passes
    its own constant, `VariantsBlockPresenter::VARIANT_ROW_THUMBNAIL_LIMIT`
    from `variants-group.blade.php`; the two used to share one
    `THUMBNAIL_LIMIT`, sized for the variant row's narrow column, which is
    why the gallery — full-width since P-22 — used to cut at 8 with empty
    space beside it).

    P-25 (docs/tasks/P-25-gallery-all-thumbs.md): `$limit === null` means
    "no limit" — every image draws as a thumbnail and "ще N" never appears,
    because `$hiddenImagesCount` below comes out to 0 when nothing is
    hidden. `gallery.blade.php` passes `null` now (the section's own limit
    was removed as a concept, not raised to a bigger number);
    `variants-group.blade.php` still passes an actual number,
    `VARIANT_ROW_THUMBNAIL_LIMIT`, since that column is too narrow for
    thumbnails to wrap onto a second row the way the full-width gallery's
    can.

    "ще N" opens the viewer on the first *hidden* image (P-21's "Готово,
    коли"), which is why `$images` — the full list — is passed to Alpine as
    `viewerImages`, not just `$visibleImages`: the thumbnail row only ever
    draws the first `$limit`, but the modal must be able to page through all
    of them.

    The overlay shows the ORIGINAL file
    (`VariantsBlockPresenter::viewerImage()` → `Storage::disk('public')
    ->url($image->path)`), never the thumbnail's derivative — P-21 is
    explicit that a derivative is never wider than the original and, for
    most of the gallery, noticeably narrower.

    Styling: resources/css/filament/rental/catalogue-variants.css
    (ADR 0019), `__viewer*` classes.
--}}
@php
    // P-25: `null` means no limit at all — the full collection is
    // "visible", so `$hiddenImagesCount` is 0 and the "ще N" branch below
    // never renders.
    $visibleImages = $limit === null ? $images : $images->take($limit);
    $hiddenImagesCount = $images->count() - $visibleImages->count();
    $viewerImages = \App\Modules\Rental\Catalogue\VariantsBlockPresenter::viewerImages($images, $alt);
@endphp
<div
    class="fi-rental-catalogue-variants__thumbs-wrap"
    x-data="{
        images: {{ \Illuminate\Support\Js::from($viewerImages) }},
        index: null,
        open(i) { this.index = i },
        close() { this.index = null },
        prev() { if (this.index !== null && this.index > 0) this.index-- },
        next() { if (this.index !== null && this.index < this.images.length - 1) this.index++ },
    }"
>
    <div class="fi-rental-catalogue-variants__thumbs">
        @foreach ($visibleImages as $i => $image)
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
                x-on:click="open({{ $i }})"
            >
        @endforeach
        @if ($hiddenImagesCount > 0)
            <span
                class="fi-rental-catalogue-variants__thumbs-more"
                x-on:click="open({{ $visibleImages->count() }})"
            >ще {{ $hiddenImagesCount }}</span>
        @endif
    </div>

    {{-- Teleported to `<body>`: a variant row's copy of this partial sits
         inside a `<td>` of the "Варіанти" table, and `position: fixed` is
         only viewport-relative while no ancestor establishes a containing
         block for it — a `transform`, `filter` or `contain` anywhere above
         (Filament's own section and table wrappers are full of them) pins
         the overlay to that box instead, so the dark canvas covers a strip
         of the page rather than the page, and scrolling the table drags it
         around. Filament teleports its own modals for exactly this reason.
         Reported 2026-09-26: opening a variant's single photo and pressing
         ←/→ drew dark vertical bands.

         `x-cloak` plus the panel-wide `[x-cloak] { display: none }` rule in
         resources/css/filament/admin-base.css: without it this overlay is
         `display: flex` from render until Alpine boots, i.e. a full-screen
         translucent sheet over every product card that has photos (P-21,
         "Рішення після ревʼю"). --}}
    <template x-teleport="body">
    <div
        x-cloak
        x-show="index !== null"
        x-on:keydown.window.escape="close()"
        {{-- The arrow keys only belong to an open viewer, and when it is open
             they must not also do what they normally do: scroll. Without
             `preventDefault()` a viewer holding a single image — every
             variant's own set today — reacted to ←/→ by scrolling the
             variants table sideways under the overlay while `prev()`/`next()`
             correctly did nothing, which is what the bands came from. --}}
        x-on:keydown.window.arrow-left="if (index !== null) { $event.preventDefault(); prev() }"
        x-on:keydown.window.arrow-right="if (index !== null) { $event.preventDefault(); next() }"
        x-on:click.self="close()"
        class="fi-rental-catalogue-variants__viewer"
        role="dialog"
        aria-modal="true"
    >
        <template x-if="index !== null">
            <div class="fi-rental-catalogue-variants__viewer-inner" x-on:click.stop>
                <button
                    type="button"
                    class="fi-rental-catalogue-variants__viewer-close"
                    x-on:click="close()"
                    aria-label="Закрити"
                >&times;</button>

                <button
                    type="button"
                    x-show="index > 0"
                    class="fi-rental-catalogue-variants__viewer-nav fi-rental-catalogue-variants__viewer-nav--prev"
                    x-on:click="prev()"
                    aria-label="Попереднє зображення"
                >&lsaquo;</button>

                <button
                    type="button"
                    x-show="index < images.length - 1"
                    class="fi-rental-catalogue-variants__viewer-nav fi-rental-catalogue-variants__viewer-nav--next"
                    x-on:click="next()"
                    aria-label="Наступне зображення"
                >&rsaquo;</button>

                <figure class="fi-rental-catalogue-variants__viewer-figure">
                    {{-- P-25 (docs/tasks/P-25-gallery-all-thumbs.md): `width`/
                         `height` bound from the same `images[index]` data the
                         caption already reads below — without them the box
                         has no known size between `:src` changing and the new
                         image decoding, and the overlay's own
                         `rgba(0,0,0,0.75)` canvas shows through the gap as
                         dark vertical bars while paging with ←/→. Same rule
                         P-19 already applied to the thumbnails
                         (`VariantsBlockPresenter::thumbnail()`), just missed
                         here. `x-bind` removes the attribute outright when
                         the value is `null` (Alpine's own behaviour, not
                         special-cased here), so a row without stored
                         dimensions gets no `width=""`/`height=""` — it falls
                         back to being sized only once the image decodes,
                         same as before this fix. --}}
                    <img
                        :src="images[index].src"
                        :alt="images[index].alt"
                        :width="images[index].width"
                        :height="images[index].height"
                        class="fi-rental-catalogue-variants__viewer-image"
                    >
                    <figcaption class="fi-rental-catalogue-variants__viewer-caption">
                        <span
                            x-show="images[index].width && images[index].height"
                            x-text="images[index].width + ' × ' + images[index].height"
                        ></span>
                        <span x-show="images[index].sizeLabel" x-text="images[index].sizeLabel"></span>
                        <span
                            x-show="images[index].isDerivative"
                            class="fi-rental-catalogue-variants__viewer-note"
                        >Копія зі старого сайту — оригінал утрачено</span>
                    </figcaption>
                </figure>
            </div>
        </template>
    </div>
    </template>
</div>
