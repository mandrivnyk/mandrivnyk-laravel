{{-- docs/tasks/P-06-rental-catalogue-page.md: the category tree, rendered in
     full (no lazy expansion — the whole point of expand/collapse here is
     purely visual, handled client-side by Alpine in tree-node.blade.php, so
     it never round-trips to the server). --}}
{{-- docs/tasks/P-10-catalogue-tree-styles.md: styling lives in
     resources/css/filament/rental/catalogue-tree.css, registered as a
     Filament asset — no Tailwind, no Filament's own fi-* classes. --}}
<div class="fi-rental-catalogue-tree">
    <div class="fi-rental-catalogue-tree__toolbar">
        <button
            type="button"
            wire:click="resetCategory"
            class="fi-rental-catalogue-tree__reset {{ $selectedCategoryId === null ? 'fi-rental-catalogue-tree__reset--active' : '' }}"
        >
            Усі товари
        </button>

        {{-- docs/tasks/P-11-catalogue-polish.md item 4 / ADR 0019 (uточнення
             2026-09-24): a checkbox is a form field that would exist without
             this screen, so it takes Filament's own `fi-checkbox-input`. --}}
        <label class="fi-rental-catalogue-tree__toggle-descendants">
            <input type="checkbox" wire:model.live="includeDescendants" class="fi-checkbox-input fi-rental-catalogue-tree__checkbox" />
            включно з підкатегоріями
        </label>
    </div>

    {{-- docs/tasks/P-08-catalogue-layout.md item 3: the same explanation as
         before (P-06), but as a collapsed disclosure instead of a standing
         paragraph — it stays reachable in the markup without pushing the
         tree itself down by six lines of text. The counters also carry this
         text (shortened) as a `title` tooltip — see tree-node.blade.php. --}}
    <details class="fi-rental-catalogue-tree__legend">
        <summary class="fi-rental-catalogue-tree__legend-summary">Про лічильники</summary>
        <p class="fi-rental-catalogue-tree__legend-body">
            Лічильники — «власних» / «з підкатегоріями» — рахують різні товари, не суму зв'язків:
            те саме дерево в старій адмінці Webasyst показувало більше, бо додавало товар стільки
            разів, у скількох категоріях піддерева він лежить.
        </p>
    </details>

    <ul class="fi-rental-catalogue-tree__list">
        @foreach ($roots as $root)
            @include('filament.rental.catalogue.tree-node', ['node' => $root, 'selectedCategoryId' => $selectedCategoryId, 'expandedCategoryIds' => $expandedCategoryIds])
        @endforeach
    </ul>
</div>
