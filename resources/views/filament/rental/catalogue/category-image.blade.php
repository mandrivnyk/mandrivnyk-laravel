{{--
    P-51 (docs/tasks/P-51-category-image.md): the category's one picture,
    read-only on the edit form. `$image` is `$category->image`
    (`CatalogueCategoryImage`), or null when the category has none.

    Shows the stored file itself, not a derivative: the files here are small
    (the legacy plugin kept a 200 px copy, originals are a few hundred
    pixels), and "what the site shows" is what the manager wants to see.
    `source = derivative` means the original was lost and this is the public
    copy; that is said under the picture, quietly, as on the product gallery.

    Styling: resources/css/filament/rental/catalogue-variants.css (ADR 0019),
    classes `fi-rental-catalogue-variants__category-image*`. No Tailwind
    utility classes (the panel does not load them) and no comments inside
    attributes (P-38).
--}}
@php
    $disk = \Illuminate\Support\Facades\Storage::disk('public');
@endphp

<div class="fi-rental-catalogue-variants__category-image">
    @if ($image === null)
        <p class="fi-rental-catalogue-variants__empty">У категорії немає зображення.</p>
    @else
        <img
            class="fi-rental-catalogue-variants__category-image-img"
            src="{{ $disk->url($image->path) }}"
            @if ($image->width && $image->height)
                width="{{ $image->width }}"
                height="{{ $image->height }}"
            @endif
            alt="{{ $alt }}"
            loading="lazy"
        >
        <p class="fi-rental-catalogue-variants__muted">
            {{ $image->original_filename }}@if ($image->width && $image->height), {{ $image->width }}×{{ $image->height }} px @endif
            @if ($image->source === \App\Modules\Rental\Models\CatalogueCategoryImage::SOURCE_DERIVATIVE)
                <span class="fi-rental-catalogue-variants__viewer-note">— оригінал втрачено, це збережена копія</span>
            @endif
        </p>
    @endif
</div>
