{{-- docs/tasks/P-09-catalogue-bulk-actions.md, "Ручний порядок": Webasyst
     showed an explanation in this exact spot instead of quietly disabling
     drag — the card explicitly rejects the silent alternative. This is the
     one place that explanation lives now; `RentalCatalogue::canReorder()`
     and `::reorderUnavailableReason()` decide which branch renders. --}}
<div class="fi-rental-catalogue-reorder-hint">
    @if ($reorderable)
        <p class="fi-rental-catalogue-reorder-hint__ok">
            Перетягуванням рядків можна змінити порядок товарів у цій категорії.
        </p>
    @else
        <p class="fi-rental-catalogue-reorder-hint__disabled">
            Ручний порядок недоступний: {{ $reason }}.
        </p>
    @endif
</div>
