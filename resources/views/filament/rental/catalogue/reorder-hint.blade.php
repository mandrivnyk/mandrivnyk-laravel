{{-- docs/tasks/P-09-catalogue-bulk-actions.md, "Ручний порядок": Webasyst
     showed an explanation in this exact spot instead of quietly disabling
     drag — the card explicitly rejects the silent alternative. This is the
     one place that explanation lives now; `RentalCatalogue::canReorder()`
     and `::reorderUnavailableReason()` decide which branch renders. --}}
<div class="fi-rental-catalogue-reorder-hint">
    @if ($reorderable)
        <p class="fi-rental-catalogue-reorder-hint__ok">
            {{ __('Щоб змінити порядок товарів у цій категорії, натисніть кнопку сортування над списком, і тоді тягніть рядки. Без неї рядок тягнеться як посилання на товар.') }}
        </p>
    @else
        <p class="fi-rental-catalogue-reorder-hint__disabled">
            {{ __('Ручний порядок недоступний: :v1.', ['v1' => $reason]) }}
        </p>
    @endif
</div>
