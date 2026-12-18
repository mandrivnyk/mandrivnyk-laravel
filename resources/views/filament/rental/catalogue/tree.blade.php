{{-- docs/tasks/P-06-rental-catalogue-page.md: the category tree, rendered in
     full (no lazy expansion — the whole point of expand/collapse here is
     purely visual, handled client-side by Alpine in tree-node.blade.php, so
     it never round-trips to the server). --}}
{{-- docs/tasks/P-10-catalogue-tree-styles.md: styling lives in
     resources/css/filament/rental/catalogue-tree.css, registered as a
     Filament asset — no Tailwind, no Filament's own fi-* classes. --}}
{{-- docs/tasks/P-134-category-tree-drag.md: drag-to-reorder with plain Alpine
     and HTML5 drag events, no library. Only the handle starts a drag (a
     <button> does not in Firefox). `over` calls preventDefault, which is what
     makes a spot a drop target, only inside the list the dragged row already
     lives in, so a foreign list shows "not allowed" and never fires `drop`.
     That is the courtesy; the guard is RentalCatalogue::reorderCategories(),
     which refuses any id set that is not exactly the children of the parent
     it was sent for. A drag cancelled with Esc puts the rows back.
     No comments inside the attribute below: a double quote there would end
     it (P-28). --}}
<div
    class="adm-rental-catalogue-tree"
    x-data="{
        dragged: null,
        before: [],
        dropped: false,
        start(event) {
            const row = event.target.closest('li[data-category-id]');
            if (! row) { return; }
            this.dragged = row;
            this.dropped = false;
            this.before = Array.from(row.parentElement.children);
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', row.dataset.categoryId);
            event.dataTransfer.setDragImage(row.firstElementChild, 0, 0);
        },
        over(event) {
            if (! this.dragged) { return; }
            const target = event.target.closest('li[data-category-id]');
            if (! target || target.parentElement !== this.dragged.parentElement) { return; }
            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
            if (target === this.dragged) { return; }
            const box = target.firstElementChild.getBoundingClientRect();
            const after = event.clientY > box.top + box.height / 2;
            target.parentElement.insertBefore(this.dragged, after ? target.nextElementSibling : target);
        },
        drop(event) {
            if (! this.dragged) { return; }
            event.preventDefault();
            this.dropped = true;
            const list = this.dragged.parentElement;
            const ids = Array.from(list.children).map((row) => Number(row.dataset.categoryId));
            const was = this.before.map((row) => Number(row.dataset.categoryId));
            if (ids.join(',') === was.join(',')) { return; }
            const parent = list.dataset.parentId === '' ? null : Number(list.dataset.parentId);
            $wire.reorderCategories(parent, ids);
        },
        end() {
            if (this.dragged && ! this.dropped) {
                this.before.forEach((row) => this.dragged.parentElement.appendChild(row));
            }
            this.dragged = null;
        }
    }"
    x-on:dragstart="start($event)"
    x-on:dragover="over($event)"
    x-on:drop="drop($event)"
    x-on:dragend="end()"
>
    <div class="adm-rental-catalogue-tree__toolbar">
        <button
            type="button"
            wire:click="resetCategory"
            class="adm-rental-catalogue-tree__reset {{ $selectedCategoryId === null ? 'adm-rental-catalogue-tree__reset--active' : '' }}"
        >
            {{ __('Усі товари') }}
        </button>

        {{-- docs/tasks/P-11-catalogue-polish.md item 4 / ADR 0019 (uточнення
             2026-09-24): a checkbox is a form field that would exist without
             this screen, so it takes Filament's own `fi-checkbox-input`. --}}
        <label class="adm-rental-catalogue-tree__toggle-descendants">
            <input type="checkbox" wire:model.live="includeDescendants" class="fi-checkbox-input adm-rental-catalogue-tree__checkbox" />
            {{ __('включно з підкатегоріями') }}
        </label>
    </div>

    {{-- docs/tasks/P-08-catalogue-layout.md item 3: the same explanation as
         before (P-06), but as a collapsed disclosure instead of a standing
         paragraph — it stays reachable in the markup without pushing the
         tree itself down by six lines of text. The counters also carry this
         text (shortened) as a `title` tooltip — see tree-node.blade.php. --}}
    <details class="adm-rental-catalogue-tree__legend">
        <summary class="adm-rental-catalogue-tree__legend-summary">{{ __('Про лічильники') }}</summary>
        <p class="adm-rental-catalogue-tree__legend-body">
            {{ __('Лічильники — «власних» / «з підкатегоріями» — рахують різні товари, не суму зв\'язків: те саме дерево в старій адмінці Webasyst показувало більше, бо додавало товар стільки разів, у скількох категоріях піддерева він лежить.') }}
        </p>
    </details>

    <ul class="adm-rental-catalogue-tree__list" data-parent-id="">
        @foreach ($roots as $root)
            @include('filament.rental.catalogue.tree-node', ['node' => $root, 'selectedCategoryId' => $selectedCategoryId, 'expandedCategoryIds' => $expandedCategoryIds])
        @endforeach
    </ul>
</div>
