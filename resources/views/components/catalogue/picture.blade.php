{{--
    docs/tasks/P-16-product-images.md, docs/architecture/rental-schema.md
    "Зображення товарів і варіантів": storefront-only <picture> for one
    `CatalogueImage`. Not used by the admin — P-16 explicitly leaves the
    admin's own image screen to a separate card.

    Props:
    - image (App\Modules\Rental\Models\CatalogueImage, required): supplies
      `path`, `width`, `height` (the latter two may be null on legacy rows
      the ETL did not backfill — see the model).
    - alt (string, required): composed by the caller from the product's/
      variant's own bilingual name (ADR 0009) — this component does not
      know about `CatalogueProduct`/`CatalogueProductVariant` translations,
      it only renders the text it is given. The card requires `alt` never
      be empty; this component does not enforce that itself.
    - eager (bool, default false): true drops `loading="lazy"` for images
      above the fold (the card: "loading=\"lazy\" за замовчуванням і
      можливість вимкнути його для першого екрана").

    - sizes (string|null, default null; P-446): the `sizes` attribute for the <source>s and the <img>. Null
      prints none, as before. The product gallery uses it, so a thumbnail does not fetch the 1600 px file.

    Source order is AVIF, WebP, JPEG (the card's required order) — browsers
    pick the first `<source>` they can decode, so this is not cosmetic.
--}}
@props([
    'image',
    'alt',
    'eager' => false,
    'sizes' => null,
])

@php
    /** @var \App\Modules\Rental\Images\ImageDerivativeService $derivatives */
    $derivatives = app(\App\Modules\Rental\Images\ImageDerivativeService::class);
    $disk = \Illuminate\Support\Facades\Storage::disk('public');

    $widths = $derivatives->applicableWidths($image->width);
    $largestWidth = $widths === [] ? null : max($widths);

    $srcset = fn (string $format) => collect($widths)
        ->map(fn (int $width) => $disk->url($derivatives->derivativePath($image->path, $width, $format)).' '.$width.'w')
        ->implode(', ');

    $fallbackSrc = $largestWidth === null
        ? $disk->url($image->path)
        : $disk->url($derivatives->derivativePath($image->path, $largestWidth, 'jpeg'));
@endphp

<picture {{ $attributes }}>
    <source type="image/avif" srcset="{{ $srcset('avif') }}"@if($sizes !== null) sizes="{{ $sizes }}"@endif>
    <source type="image/webp" srcset="{{ $srcset('webp') }}"@if($sizes !== null) sizes="{{ $sizes }}"@endif>
    <source type="image/jpeg" srcset="{{ $srcset('jpeg') }}"@if($sizes !== null) sizes="{{ $sizes }}"@endif>
    <img
        src="{{ $fallbackSrc }}"
        alt="{{ $alt }}"
        @if($sizes !== null) sizes="{{ $sizes }}" @endif
        @if($image->width !== null) width="{{ $image->width }}" @endif
        @if($image->height !== null) height="{{ $image->height }}" @endif
        @unless($eager) loading="lazy" @endunless
    >
</picture>
