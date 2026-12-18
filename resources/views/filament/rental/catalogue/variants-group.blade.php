{{--
    One state group ("б/в" or "нові") of the P-18 variants block — see
    variants.blade.php for where `$variants` comes from and what is already
    eager-loaded. `$title` and `$emptyText` are plain strings the parent
    passes in.

    P-19 (docs/tasks/P-19-variants-block-polish.md): thumbnail `src` is the
    narrowest derivative that fits — the original only as a fallback when
    that derivative is missing from disk, see
    `VariantsBlockPresenter::thumbnail()` — capped at
    `VariantsBlockPresenter::VARIANT_ROW_THUMBNAIL_LIMIT` (P-22: this
    column's own limit — see the constant's own docblock; P-25 removed the
    gallery section's equivalent limit entirely, but this column's stays,
    since rows here are too narrow for thumbnails to wrap onto a second
    line) per cell with the remainder collapsed into a "ще N" count,
    `width`/`height` set from that same derivative, and `alt` composed from
    the product's/variant's own name — never `original_filename`.

    P-20 (docs/tasks/P-20-variants-block-layout.md): the image cell shows
    the variant's **own** picks (`$variant->images`) only — never
    `CatalogueProductVariant::displayImages()`'s fallback to the product's
    full gallery, which used to make every row without its own set repeat
    the same photos (648 of 664 variants, measured 2026-09-26). A variant
    with no own picks shows a muted "як у товару" instead; the product's
    gallery itself is shown once, by the separate "Зображення" section
    (`filament.rental.catalogue.gallery`).

    P-21 (docs/tasks/P-21-image-viewer.md): a click on any thumbnail here
    opens the full-size viewer — `image-viewer.blade.php`, shared with the
    "Зображення" section's own gallery.

    P-64 (docs/tasks/P-64-create-variant.md): the last column is the row's
    actions. Only a variant without `legacy_id` (`isManual()`) has "Змінити" and
    "Видалити"; an imported one says in words that it is view-only — a missing
    button would read as "forgot", a sentence reads as a rule.

    P-79 (docs/tasks/P-79-why-read-only.md): the row's text is the short form;
    the full explanation (why, until when, where to fix now) stands in plain
    view under the block, in variants.blade.php.

    P-28 (docs/tasks/P-28-gallery-editing.md): the image cells of this table stay read-only —
    the `@include` below does not pass `editable`, so
    `image-viewer.blade.php` defaults it to `false` and draws no editing
    controls or drag handles here. Only the "Зображення" section
    (`gallery.blade.php`) passes `editable => true`.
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
        <table class="fi-rental-catalogue-variants__table adm-rows">
            <colgroup>
                <col class="fi-rental-catalogue-variants__col--name">
                <col class="fi-rental-catalogue-variants__col--article">
                <col class="fi-rental-catalogue-variants__col--barcode">
                <col class="fi-rental-catalogue-variants__col--price">
                <col class="fi-rental-catalogue-variants__col--availability">
                <col class="fi-rental-catalogue-variants__col--stock">
                <col class="fi-rental-catalogue-variants__col--images">
                <col class="fi-rental-catalogue-variants__col--actions">
            </colgroup>
            <thead>
                {{-- Headers never break inside a word (P-20): the `th` rule
                     in the stylesheet keeps them on one line. --}}
                <tr>
                    <th>{{ __('Варіант') }}</th>
                    <th>{{ __('Артикул') }}</th>
                    <th>{{ __('Штрихкод') }}</th>
                    <th class="fi-rental-catalogue-variants__cell--number">{{ __('Ціна') }}</th>
                    <th>{{ __('Доступність') }}</th>
                    <th>{{ __('У постачальника') }}</th>
                    <th>{{ __('Зображення') }}</th>
                    <th>{{ __('Дії') }}</th>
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
                    @endphp
                    <tr>
                        {{-- `--atomic` cells never break inside a word and
                             clip with an ellipsis instead of spilling into
                             the next column; only the name may wrap (P-20). --}}
                        <td class="fi-rental-catalogue-variants__cell--name">{{ $columnLabel ?? '—' }}</td>
                        <td class="fi-rental-catalogue-variants__cell--atomic">{{ $variant->article ?? '—' }}</td>
                        <td class="fi-rental-catalogue-variants__cell--atomic">{{ $variant->barcode ?? '—' }}</td>
                        <td class="fi-rental-catalogue-variants__cell--number fi-rental-catalogue-variants__cell--atomic">
                            {{ $variant->price !== null ? number_format((float) $variant->price, 0, ',', ' ').' '.__('грн') : '—' }}
                        </td>
                        <td class="fi-rental-catalogue-variants__cell--atomic">
                            <span class="fi-rental-catalogue-variants__badge {{ $variant->is_available ? 'fi-rental-catalogue-variants__badge--available' : 'fi-rental-catalogue-variants__badge--unavailable' }}">
                                {{ $variant->is_available ? __('Доступний') : __('Недоступний') }}
                            </span>
                        </td>
                        <td class="fi-rental-catalogue-variants__cell--stock">
                            @if ($stocks->isEmpty())
                                <span class="fi-rental-catalogue-variants__muted">{{ __('даних немає') }}</span>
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
                                <span class="fi-rental-catalogue-variants__muted">{{ __('як у товару') }}</span>
                            @else
                                @include('filament.rental.catalogue.image-viewer', [
                                    'images' => $images,
                                    'alt' => $alt,
                                    'limit' => \App\Modules\Rental\Catalogue\VariantsBlockPresenter::VARIANT_ROW_THUMBNAIL_LIMIT,
                                ])
                            @endif
                        </td>
                        <td class="fi-rental-catalogue-variants__cell--actions">
                            @if ($variant->isManual())
                                {{-- P-64: buttons only on a hand-made variant;
                                     the Livewire action re-checks it. The
                                     badge sits here, not in the name cell,
                                     so the name stays exactly the name. --}}
                                <span class="fi-rental-catalogue-variants__badge fi-rental-catalogue-variants__badge--manual">{{ __('створено вручну') }}</span>
                                <button
                                    type="button"
                                    class="fi-rental-catalogue-gallery__button"
                                    wire:click="mountAction('editVariant', { variant: {{ $variant->id }} })"
                                >{{ __('Змінити') }}</button>
                                <button
                                    type="button"
                                    class="fi-rental-catalogue-gallery__button"
                                    wire:click="mountAction('deleteVariant', { variant: {{ $variant->id }} })"
                                >{{ __('Видалити') }}</button>
                            @else
                                <span class="fi-rental-catalogue-variants__muted">{{ __('з ETL, лише перегляд до перемикання') }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
