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
    its own constant, `VariantsBlockPresenter::GALLERY_THUMBNAIL_LIMIT` from
    `gallery.blade.php`, `VariantsBlockPresenter::VARIANT_ROW_THUMBNAIL_LIMIT`
    from `variants-group.blade.php`; the two used to share one
    `THUMBNAIL_LIMIT`, sized for the variant row's narrow column, which is
    why the gallery — full-width since P-22 — used to cut at 8 with empty
    space beside it).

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
    $visibleImages = $images->take($limit);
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

    {{-- `x-cloak` plus the panel-wide `[x-cloak] { display: none }` rule in
         resources/css/filament/admin-base.css: without it this overlay is
         `display: flex` from render until Alpine boots, i.e. a full-screen
         translucent sheet over every product card that has photos (P-21,
         "Рішення після ревʼю"). --}}
    <div
        x-cloak
        x-show="index !== null"
        x-on:keydown.window.escape="close()"
        x-on:keydown.window.arrow-left="prev()"
        x-on:keydown.window.arrow-right="next()"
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
                    <img
                        :src="images[index].src"
                        :alt="images[index].alt"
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
</div>
