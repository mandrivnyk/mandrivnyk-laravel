{{--
    One state group ("б/в" or "нові") of the P-18 variants block — see
    variants.blade.php for where `$variants` comes from and what is already
    eager-loaded. `$title` and `$emptyText` are plain strings the parent
    passes in.

    P-19 (docs/tasks/P-19-variants-block-polish.md): thumbnail `src` is the
    narrowest derivative that fits — the original only as a fallback when
    that derivative is missing from disk, see
    `VariantsBlockPresenter::thumbnail()` — capped at
    `VariantsBlockPresenter::THUMBNAIL_LIMIT` per cell with the remainder
    collapsed into a "ще N" count, `width`/`height` set from that same
    derivative, and `alt` composed from the product's/variant's own name —
    never `original_filename`.

    P-20 (docs/tasks/P-20-variants-block-layout.md): the image cell shows
    the variant's **own** picks (`$variant->images`) only — never
    `CatalogueProductVariant::displayImages()`'s fallback to the product's
    full gallery, which used to make every row without its own set repeat
    the same photos (648 of 664 variants, measured 2026-09-26). A variant
    with no own picks shows a muted "як у товару" instead; the product's
    gallery itself is shown once, by the separate "Зображення" section
    (`filament.rental.catalogue.gallery`).
--}}

<div class="fi-rental-catalogue-variants__group">
    <h3 class="fi-rental-catalogue-variants__group-title">
        {{ $title }}
        <span class="fi-rental-catalogue-variants__group-count">({{ $variants->count() }})</span>
    </h3>

    @if ($variants->isEmpty())
        {{-- Card's four states, "Лише б/в" / "Лише нові, б/в немає": the
             other group's absence is said in words, not just an omitted
             table. --}}
        <p class="fi-rental-catalogue-variants__group-empty">{{ $emptyText }}</p>
    @else
        <table class="fi-rental-catalogue-variants__table">
            <colgroup>
                <col class="fi-rental-catalogue-variants__col--name">
                <col class="fi-rental-catalogue-variants__col--article">
                <col class="fi-rental-catalogue-variants__col--barcode">
                <col class="fi-rental-catalogue-variants__col--price">
                <col class="fi-rental-catalogue-variants__col--availability">
                <col class="fi-rental-catalogue-variants__col--stock">
                <col class="fi-rental-catalogue-variants__col--images">
            </colgroup>
            <thead>
                {{-- Headers never break inside a word (P-20): the `th` rule
                     in the stylesheet keeps them on one line. --}}
                <tr>
                    <th>Варіант</th>
                    <th>Артикул</th>
                    <th>Штрихкод</th>
                    <th class="fi-rental-catalogue-variants__cell--number">Ціна</th>
                    <th>Доступність</th>
                    <th>У постачальника</th>
                    <th>Зображення</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($variants as $variant)
                    @php
                        $columnLabel = \App\Modules\Rental\Catalogue\VariantsBlockPresenter::variantColumnLabel($variant);
                        $alt = \App\Modules\Rental\Catalogue\VariantsBlockPresenter::imageAlt($variant->product, $variant);
                        // P-20: the variant's own picks only — see the
                        // partial's own docblock above for why this is no
                        // longer displayImages().
                        $images = $variant->images;
                        $stocks = $variant->supplierStocks;
                        $visibleImages = $images->take(\App\Modules\Rental\Catalogue\VariantsBlockPresenter::THUMBNAIL_LIMIT);
                        $hiddenImagesCount = $images->count() - $visibleImages->count();
                    @endphp
                    <tr>
                        {{-- `--atomic` cells never break inside a word and
                             clip with an ellipsis instead of spilling into
                             the next column; only the name may wrap (P-20). --}}
                        <td class="fi-rental-catalogue-variants__cell--name">{{ $columnLabel ?? '—' }}</td>
                        <td class="fi-rental-catalogue-variants__cell--atomic">{{ $variant->article ?? '—' }}</td>
                        <td class="fi-rental-catalogue-variants__cell--atomic">{{ $variant->barcode ?? '—' }}</td>
                        <td class="fi-rental-catalogue-variants__cell--number fi-rental-catalogue-variants__cell--atomic">
                            {{ $variant->price !== null ? number_format((float) $variant->price, 2, ',', ' ').' грн' : '—' }}
                        </td>
                        <td class="fi-rental-catalogue-variants__cell--atomic">
                            <span class="fi-rental-catalogue-variants__badge {{ $variant->is_available ? 'fi-rental-catalogue-variants__badge--available' : 'fi-rental-catalogue-variants__badge--unavailable' }}">
                                {{ $variant->is_available ? 'Доступний' : 'Недоступний' }}
                            </span>
                        </td>
                        <td class="fi-rental-catalogue-variants__cell--stock">
                            @if ($stocks->isEmpty())
                                <span class="fi-rental-catalogue-variants__muted">даних немає</span>
                            @else
                                <ul class="fi-rental-catalogue-variants__stocks">
                                    @foreach ($stocks as $stock)
                                        <li>{{ $stock->supplier?->name ?? '—' }}: {{ $stock->quantity }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </td>
                        <td>
                            @if ($images->isEmpty())
                                {{-- P-20: this is the variant's *own* set
                                     being empty, not "no photo exists" — the
                                     product's gallery (shown once, in
                                     "Зображення") may well have some. --}}
                                <span class="fi-rental-catalogue-variants__muted">як у товару</span>
                            @else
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
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
