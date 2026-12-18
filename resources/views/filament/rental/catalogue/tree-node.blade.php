@php
    $isSelected = $selectedCategoryId === $node->category->id;
    $label = \App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource::categoryLabel($node->category);
    $isHidden = ! $node->category->is_active;
    $hasUk = $node->category->translations->contains('locale', 'uk');
    // docs/tasks/P-11-catalogue-polish.md item 1: roots are always in
    // $expandedCategoryIds; a selected category's ancestors are added by
    // RentalCatalogue::expandedCategoryIds() — everything else starts
    // collapsed. See tree.blade.php for where the array comes from.
    $isExpanded = in_array($node->category->id, $expandedCategoryIds, true);

    $labelClass = 'adm-rental-catalogue-tree-node__label';
    if ($isSelected) {
        $labelClass .= ' adm-rental-catalogue-tree-node__label--selected';
    } elseif ($isHidden) {
        $labelClass .= ' adm-rental-catalogue-tree-node__label--hidden';
    }
@endphp

{{-- Depth is not baked in: this partial includes itself for however many
     levels the data has (docs/tasks/P-06-rental-catalogue-page.md: "Глибину
     не зашивай"). --}}
<li class="adm-rental-catalogue-tree-node" x-data="{ open: {{ $isExpanded ? 'true' : 'false' }} }" data-category-id="{{ $node->category->id }}">
    <div class="adm-rental-catalogue-tree-node__row">
        {{-- docs/tasks/P-134: the drag handle; the row moves among its siblings only. --}}
        <span
            class="adm-rental-catalogue-tree-node__handle"
            draggable="true"
            title="{{ __('Потягніть, щоб змінити порядок серед сестер') }}"
            aria-label="{{ __('Змінити порядок') }}"
        >&#8942;&#8942;</span>

        @if (count($node->children))
            <button type="button" x-on:click="open = ! open" class="adm-rental-catalogue-tree-node__toggle">
                <span x-show="open">&#9662;</span>
                <span x-show="!open" x-cloak>&#9656;</span>
            </button>
        @else
            <span class="adm-rental-catalogue-tree-node__spacer"></span>
        @endif

        {{-- docs/tasks/P-10: long names are clipped with an ellipsis, not
             wrapped — the `title` attribute is the only way to recover the
             full name, since CSS truncation alone hides it. --}}
        <button
            type="button"
            wire:click="selectCategory({{ $node->category->id }})"
            class="{{ $labelClass }}"
            title="{{ $label }}"
        >
            {{ $label }}
        </button>

        <span
            class="adm-rental-catalogue-tree-node__counters"
            title="{{ __('Власних / з підкатегоріями (різні товари, без урахування повторів)') }}"
        >
            {{ $node->ownCount }} / {{ $node->subtreeCount }}
        </span>

        {{-- docs/tasks/P-11-catalogue-polish.md item 4 / ADR 0019 (уточнення
             2026-09-24): a status marker is a Filament-shaped element, so it
             takes `fi-badge` alongside our own colour modifiers. `fi-badge`
             loads after this module's own stylesheet (`rental-catalogue-tree.css`
             registered ahead of `filament/filament/app.css` — see the port
             report), so at equal specificity its plain gray background/text
             would win over `--hidden`/`--warning` and erase the colour
             distinction these badges exist for; the light-mode variant
             selectors below are compounded with the base class to outrank
             it. The dark-mode selectors already outrank it (two classes vs
             `fi-badge`'s one) without changes. --}}
        @if ($isHidden)
            <span
                class="fi-badge adm-rental-catalogue-tree-node__badge adm-rental-catalogue-tree-node__badge--hidden"
                title="{{ __('Прихована категорія (is_active = false)') }}"
            >
                {{ __('прихована') }}
            </span>
        @endif

        @unless ($hasUk)
            <span
                class="fi-badge adm-rental-catalogue-tree-node__badge adm-rental-catalogue-tree-node__badge--warning"
                title="{{ __('Немає рядка перекладу locale=uk') }}"
            >
                uk?
            </span>
        @endunless
    </div>

    @if (count($node->children))
        <ul x-show="open" class="adm-rental-catalogue-tree__list adm-rental-catalogue-tree-node__children" data-parent-id="{{ $node->category->id }}">
            @foreach ($node->children as $child)
                @include('filament.rental.catalogue.tree-node', ['node' => $child, 'selectedCategoryId' => $selectedCategoryId, 'expandedCategoryIds' => $expandedCategoryIds])
            @endforeach
        </ul>
    @endif
</li>
