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

    P-28 (docs/tasks/P-28-gallery-editing.md): `$editable` (default `false`)
    turns on the hand-editing controls — a drag handle plus "Замінити" /
    "Прибрати" / "Варіанти" per thumbnail, and the drag-and-drop reordering
    on the thumbs container itself. Only `gallery.blade.php` passes `true`:
    the "Варіанти" table's own row (`variants-group.blade.php`) is read-only
    by design (ADR 0021, P-18) and this card's own boundary does not touch
    that. `$hasVariants` (also `gallery.blade.php`-only) hides the
    "Варіанти" button and the assigned-variants note entirely for a product
    with zero variants — nothing to assign a photo to yet.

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

    P-26 (docs/tasks/P-26-viewer-focus.md): the overlay declares itself
    `role="dialog"`/`aria-modal="true"` but did not behave modally — the
    page behind it kept focus, so opening the viewer left `:focus-visible`'s
    own outline sitting on whatever was focused before (measured: `main
    #fi-main-content`, Filament's own programmatic-focus target,
    `tabindex="-1"`), and `rgba(0,0,0,0.75)` over it read as dark vertical
    bars. Four things now hold:

    1. Opening moves focus into the dialog (the close button).
    2. `Tab`/`Shift+Tab` cannot leave the dialog while it is open.
    3. Closing (`Esc`, outside click, the close button) returns focus to
       the exact thumbnail (or "ще N") that was clicked to open it.
    4. No `outline: none` anywhere in our styles — the fix is the focus
       *contract*, not the ring some browser paints around whatever holds
       focus.

    `inert` on `main#fi-main-content` was the card's own suggestion — do
    that and 1/2 fall out for free, since `main` stops being focusable
    (obvious candidate: the sole ancestor of everything the page draws).
    It does not by itself, though: this panel renders both a topbar and a
    sidebar (`AdminPanelProvider` sets neither `topbar(false)` nor
    `navigation(false)`, so both Filament defaults — `hasTopbar()` and
    `hasNavigation()` both true — apply), and Filament's own layout
    (`vendor/filament/filament/resources/views/components/layout/index.blade.php`)
    renders the topbar and the sidebar as **siblings** of `main`, not
    descendants of it — checked directly against a rendered admin page,
    2026-09-27 (`fi-topbar-ctn`, `fi-sidebar`, `fi-main-ctn > main` all
    direct or near-direct children of `<body>`). Inerting only `main`
    would still leave every sidebar navigation link and every topbar
    control tabbable while the dialog is open — Tab would leave the
    dialog by walking into the sidebar, contract point 2 broken by the
    part of the page the card didn't have open when it measured.

    So `lockBackground()`/`unlockBackground()` below `inert` every direct
    child of `<body>` *except this dialog's own root* (`dialogEl`, a
    reference to `$el` captured once via the `x-init` on that root, since
    a teleported node is a permanent body child from boot onward — only
    its `display` toggles). This also inertizes Filament's own toast
    notifications container and — harmlessly, since they are already
    `display: none` while their own `index` is `null` — the other three
    viewers' overlay roots on the page; none of that is reachable by Tab
    or a click either way, `inert` or not. With every other top-level
    element inert, the manual keydown Tab-trap the card flags as
    unnecessary really is unnecessary: nothing outside the dialog is
    focusable to Tab onto in the first place.

    Point 3 needed one more thing the card didn't mention: `.focus()` on
    a plain `<img>` or `<span>` — what a thumbnail and "ще N" already are
    — is a silent no-op in every browser, because neither is a
    focusable element by default. `tabindex="-1"` on both (P-19/P-22's
    own elements, not "чужі елементи Filament" the card rules out touching)
    makes them programmatically focusable without adding them to the
    page's normal Tab order — the same reason `main` itself carries
    `tabindex="-1"`, per the card's own diagnosis of it. Without this,
    `close()` would restore focus to nothing and the browser would fall
    back to `<body>`, which is exactly the "лишає фокус на сторінці
    позаду" bug this card exists to fix, just relocated.

    Ordering inside `open()`/`close()` matters, per the card's own warning:
    `unlockBackground()` runs, and only then — `$nextTick` later — does
    `close()` read `triggerEl.focus()`; an inert element cannot receive
    focus, so focusing first would silently fail exactly like the `<img>`
    case above. `open()`'s own focus move waits on `$nextTick` for the
    opposite reason: the close button lives inside `<template x-if="index
    !== null">`, so it does not exist in the DOM until Alpine's own update
    cycle has run past the `index` write.

    P-28 (docs/tasks/P-28-gallery-editing.md): `!el.inert` in
    `lockBackground()`'s filter — a sibling that was already inert *before*
    this dialog opened (e.g. this same page now has more than one
    `<body>`-level element that manages its own inert state) must not be
    handed back to `unlockBackground()`'s "restore" list; restoring it would
    un-inert something this dialog never made inert in the first place. Filed
    against P-26, whose version inerted "every sibling but this dialog"
    unconditionally and then un-inerted all of them on close, including ones
    that were never this dialog's to touch.

    Do NOT put comments inside the `x-data="…"` attribute below (P-38,
    docs/tasks/P-38-viewer-markup-broken.md): a `"` in a `//` comment there
    closed the attribute, the `>` of an arrow function closed the tag, and
    the rest of the expression was printed on the page as text while Alpine
    got a truncated expression and the whole viewer went dead. Explain here.
--}}
@php
    // P-25: `null` means no limit at all — the full collection is
    // "visible", so `$hiddenImagesCount` is 0 and the "ще N" branch below
    // never renders.
    $visibleImages = $limit === null ? $images : $images->take($limit);
    $hiddenImagesCount = $images->count() - $visibleImages->count();
    $viewerImages = \App\Modules\Rental\Catalogue\VariantsBlockPresenter::viewerImages($images, $alt);
    // P-28: only gallery.blade.php passes these.
    $editable = $editable ?? false;
    $hasVariants = $hasVariants ?? false;
    // P-40: id => unique label for the whole product, from gallery.blade.php.
    $variantLabels = $variantLabels ?? [];
@endphp
<div
    class="fi-rental-catalogue-variants__thumbs-wrap"
    x-data="{
        images: {{ \Illuminate\Support\Js::from($viewerImages) }},
        index: null,
        dialogEl: null,
        triggerEl: null,
        inertSiblings: [],
        open(i, event) {
            this.triggerEl = event?.currentTarget ?? null;
            this.index = i;
            this.lockBackground();
            this.$nextTick(() => this.dialogEl?.querySelector('.fi-rental-catalogue-variants__viewer-close')?.focus());
        },
        close() {
            this.index = null;
            this.unlockBackground();
            this.$nextTick(() => {
                this.triggerEl?.focus();
                this.triggerEl = null;
            });
        },
        prev() { if (this.index !== null && this.index > 0) this.index-- },
        next() { if (this.index !== null && this.index < this.images.length - 1) this.index++ },
        lockBackground() {
            this.inertSiblings = Array.from(document.body.children).filter((el) => el !== this.dialogEl && !el.inert);
            this.inertSiblings.forEach((el) => { el.inert = true });
        },
        unlockBackground() {
            this.inertSiblings.forEach((el) => { el.inert = false });
            this.inertSiblings = [];
        },
    }"
>
    <div
        class="fi-rental-catalogue-variants__thumbs"
        {{-- P-28: drag-and-drop reorder, gallery section only. SortableJS is
             already loaded panel-wide by `filament/support` (it backs
             Filament's own Repeater/Table-column reordering) and exposes
             itself as `window.Sortable`, so this calls it directly rather
             than going through Filament's own `x-sortable` Alpine directive
             — that directive's `onEnd` only reorders the DOM node it was
             asked to move and has no hook of its own to persist the new
             order to the server, which is the whole point here. The item a
             drag moves is `.fi-rental-catalogue-gallery__item`
             (`data-image-id` on it, not on the `<img>` alone — an `<img>`
             cannot contain the handle/buttons a drag needs a stable grip
             on), gripped only by its `.fi-rental-catalogue-gallery__handle`
             child so a click on the photo itself still opens the viewer
             instead of starting a drag. --}}
        @if ($editable)
            x-init="Sortable.create($el, {
                handle: '.fi-rental-catalogue-gallery__handle',
                draggable: '.fi-rental-catalogue-gallery__item',
                animation: 150,
                ghostClass: 'fi-rental-catalogue-gallery__ghost',
                onEnd() {
                    $wire.call('reorderImages', Array.from($el.querySelectorAll('.fi-rental-catalogue-gallery__item')).map((item) => parseInt(item.dataset.imageId, 10)));
                },
            })"
        @endif
    >
        @foreach ($visibleImages as $i => $image)
            @php
                $thumb = \App\Modules\Rental\Catalogue\VariantsBlockPresenter::thumbnail($image);
            @endphp
            @if ($editable)
                <div class="fi-rental-catalogue-gallery__item" data-image-id="{{ $image->id }}">
                    <span
                        class="fi-rental-catalogue-gallery__handle"
                        title="Перетягніть, щоб змінити порядок"
                        aria-hidden="true"
                    >⠿</span>
            @endif
            <img
                src="{{ $thumb['src'] }}"
                alt="{{ $alt }}"
                @if($thumb['width'] !== null) width="{{ $thumb['width'] }}" @endif
                @if($thumb['height'] !== null) height="{{ $thumb['height'] }}" @endif
                class="fi-rental-catalogue-variants__thumb"
                loading="lazy"
                {{-- P-26: `tabindex="-1"` makes this programmatically
                     focusable (for close()'s "return focus to the
                     thumbnail that opened it") without adding it to the
                     page's normal Tab order — plain `<img>` has neither by
                     default, so without this `close()`'s `.focus()` call
                     would silently do nothing. --}}
                tabindex="-1"
                x-on:click="open({{ $i }}, $event)"
            >
            @if ($editable)
                    <div class="fi-rental-catalogue-gallery__item-actions">
                        <button
                            type="button"
                            class="fi-rental-catalogue-gallery__action"
                            wire:click="mountAction('replaceImage', { image: {{ $image->id }} })"
                        >Замінити</button>
                        <button
                            type="button"
                            class="fi-rental-catalogue-gallery__action fi-rental-catalogue-gallery__action--danger"
                            wire:click="mountAction('deleteImage', { image: {{ $image->id }} })"
                        >Прибрати</button>
                        @if ($hasVariants)
                            <button
                                type="button"
                                class="fi-rental-catalogue-gallery__action"
                                wire:click="mountAction('assignVariants', { image: {{ $image->id }} })"
                            >Варіанти</button>
                        @endif
                    </div>
                    @if ($hasVariants)
                        <p class="fi-rental-catalogue-gallery__variants-note">
                            @if ($image->variants->isNotEmpty())
                                {{-- P-40: same labels as the assign window. --}}
                                {{ $image->variants->map(
                                    fn ($variant) => $variantLabels[$variant->id] ?? \App\Modules\Rental\Catalogue\VariantsBlockPresenter::variantLabel($variant)
                                )->implode('; ') }}
                            @else
                                <span class="fi-rental-catalogue-variants__muted">без варіанта</span>
                            @endif
                        </p>
                    @endif
                </div>
            @endif
        @endforeach
        @if ($hiddenImagesCount > 0)
            <span
                class="fi-rental-catalogue-variants__thumbs-more"
                tabindex="-1"
                x-on:click="open({{ $visibleImages->count() }}, $event)"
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
        {{-- P-26: captured once, at Alpine's initial boot of this
             teleported node — `$el` here is stable for the node's whole
             lifetime, since only its `display` toggles afterwards, never
             its identity or its position (a permanent child of `<body>`
             from boot on). `lockBackground()`/`unlockBackground()` use
             this to inert every *other* top-level element while this
             dialog is the one open, and this one only. --}}
        x-init="dialogEl = $el"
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
