{{--
    docs/tasks/P-18-variants-block.md, docs/architecture/admin-catalogue.md
    §15, ADR 0021: read-only variants block on the catalogue product's admin
    card. `$groups` is `['used' => Collection, 'new' => Collection]`, built by
    `App\Modules\Rental\Catalogue\VariantsBlockPresenter::groups()` — plain
    Eloquent collections, already eager-loaded
    (`EditCatalogueProduct::mutateFormDataBeforeFill()`), no queries fire from
    this template or its included partial.

    Styling lives in resources/css/filament/rental/catalogue-variants.css,
    registered as a Filament asset (App\Providers\AppServiceProvider::boot())
    — no Tailwind, no Filament's own undocumented fi-* classes (ADR 0019),
    except where an element is Filament's own shape (none here: a variants
    table does not exist without this screen).
--}}
@php
    $used = $groups['used'] ?? collect();
    $new = $groups['new'] ?? collect();
    $isEmpty = $used->isEmpty() && $new->isEmpty();
    $hasImported = $used->concat($new)->contains(fn ($variant) => ! $variant->isManual());
@endphp

{{--
    P-64 (docs/tasks/P-64-create-variant.md): the block is no longer read-only.
    "Додати варіант" and the per-row buttons in variants-group.blade.php call
    the Filament actions of `ManagesProductVariants` on the edit page; only a
    variant without `legacy_id` gets buttons. `$priceNote` is
    `VariantPriceImpact::currentSentence()`: where the product's price and
    article on the site come from right now (ADR 0023), shown above the
    table so a change to it is seen where the variant is made.
--}}
<div class="fi-rental-catalogue-variants">
    <div class="fi-rental-catalogue-variants__toolbar">
        <button
            type="button"
            class="fi-rental-catalogue-gallery__button"
            wire:click="mountAction('createVariant')"
        >Додати варіант</button>
        @if (! empty($priceNote))
            <p class="fi-rental-catalogue-variants__price-note">{{ $priceNote }}</p>
        @endif
    </div>

    @if ($isEmpty)
        {{-- Card's four states, "Жодного варіанта": the block stays, and
             explains the emptiness instead of vanishing. --}}
        <p class="fi-rental-catalogue-variants__empty">
            У цього товару немає жодного варіанта каталогу, тому на сайті в нього
            немає ні ціни, ні артикула: вони беруться з варіантів (б/в, а коли його
            немає — перший новий). Додайте варіант кнопкою вище. Якщо тут мав бути
            перенесений з легасі варіант — перевірте імпорт: такі варіанти приходять
            з ETL і оновлюються stocksync-ом, тут їх лише видно.
        </p>
    @else
        @include('filament.rental.catalogue.variants-group', [
            'title' => 'Б/в — здається в прокат',
            'variants' => $used,
            'emptyText' => 'Б/в-варіантів немає.',
        ])
        @include('filament.rental.catalogue.variants-group', [
            'title' => 'Нові',
            'variants' => $new,
            'emptyText' => 'Нових варіантів немає.',
        ])
    @endif

    @if ($hasImported)
        {{--
            P-79 (docs/tasks/P-79-why-read-only.md, ADR 0029): the full
            explanation, always visible, never in a tooltip. Drawn only when
            the product has an imported row; a hand-made one carries none of
            it. No actions, no way around: ADR 0029 rejected unlinking.
        --}}
        <div class="fi-rental-catalogue-variants__readonly-note">
            <p class="fi-rental-catalogue-variants__readonly-note-title">Чому перенесені варіанти лише для перегляду</p>
            <p>
                Це копія зі старої адмінки, яка до перемикання лишається системою обліку.
                Наступний імпорт перезаписує в кожному такому варіанті всі поля, які можна було б
                змінити тут (стан, артикул, штрихкод, ціну, наявність, порядок і назви), тож правка
                зникла б при наступному імпорті.
            </p>
            <p>
                Так буде до перемикання: коли каталог перестане імпортуватися з легасі, редагування
                відкриється.
            </p>
            <p>
                <strong>Виправити зараз</strong> — у старій адмінці (Webasyst) прокату: значення
                приїде сюди наступним імпортом. Варіанти, створені тут вручну, змінюються тут.
            </p>
        </div>
    @endif
</div>
