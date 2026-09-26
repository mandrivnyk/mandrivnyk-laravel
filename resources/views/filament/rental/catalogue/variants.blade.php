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
@endphp

<div class="fi-rental-catalogue-variants">
    @if ($isEmpty)
        {{-- Card's four states, "Жодного варіанта": the block stays, and
             explains the emptiness instead of vanishing. --}}
        <p class="fi-rental-catalogue-variants__empty">
            У цього товару немає жодного варіанта каталогу. Варіанти приходять з
            ETL і оновлюються stocksync-ом за артикулом чи штрихкодом — якщо тут
            мало бути щось, перевірте імпорт, а не додавайте рядок тут: цей
            екран нічого не записує.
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
</div>
