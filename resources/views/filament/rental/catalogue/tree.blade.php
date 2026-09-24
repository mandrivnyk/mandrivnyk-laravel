{{-- docs/tasks/P-06-rental-catalogue-page.md: the category tree, rendered in
     full (no lazy expansion — the whole point of expand/collapse here is
     purely visual, handled client-side by Alpine in tree-node.blade.php, so
     it never round-trips to the server). --}}
<div class="fi-rental-catalogue-tree space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <button
            type="button"
            wire:click="resetCategory"
            class="text-sm font-medium {{ $selectedCategoryId === null ? 'text-primary-600' : 'text-gray-600 dark:text-gray-300' }}"
        >
            Усі товари
        </button>

        <label class="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-300">
            <input type="checkbox" wire:model.live="includeDescendants" class="fi-checkbox-input rounded border-gray-300" />
            включно з підкатегоріями
        </label>
    </div>

    {{-- docs/tasks/P-08-catalogue-layout.md item 3: the same explanation as
         before (P-06), but as a collapsed disclosure instead of a standing
         paragraph — it stays reachable in the markup without pushing the
         tree itself down by six lines of text. The counters also carry this
         text (shortened) as a `title` tooltip — see tree-node.blade.php. --}}
    <details class="text-xs text-gray-500 dark:text-gray-400">
        <summary class="cursor-pointer select-none">Про лічильники</summary>
        <p class="mt-1">
            Лічильники — «власних» / «з підкатегоріями» — рахують різні товари, не суму зв'язків:
            те саме дерево в старій адмінці Webasyst показувало більше, бо додавало товар стільки
            разів, у скількох категоріях піддерева він лежить.
        </p>
    </details>

    <ul class="space-y-0.5">
        @foreach ($roots as $root)
            @include('filament.rental.catalogue.tree-node', ['node' => $root, 'selectedCategoryId' => $selectedCategoryId])
        @endforeach
    </ul>
</div>
