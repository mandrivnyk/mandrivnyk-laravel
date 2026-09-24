@php
    $isSelected = $selectedCategoryId === $node->category->id;
    $label = \App\Modules\Rental\Filament\Resources\RentalCategories\RentalCategoryResource::categoryLabel($node->category);
    $isHidden = ! $node->category->is_active;
    $hasUk = $node->category->translations->contains('locale', 'uk');
@endphp

{{-- Depth is not baked in: this partial includes itself for however many
     levels the data has (docs/tasks/P-06-rental-catalogue-page.md: "Глибину
     не зашивай"). --}}
<li x-data="{ open: true }" data-category-id="{{ $node->category->id }}">
    <div class="flex items-center gap-1 py-0.5">
        @if (count($node->children))
            <button type="button" x-on:click="open = ! open" class="w-4 shrink-0 text-xs text-gray-400">
                <span x-show="open">&#9662;</span>
                <span x-show="!open" x-cloak>&#9656;</span>
            </button>
        @else
            <span class="w-4 shrink-0"></span>
        @endif

        <button
            type="button"
            wire:click="selectCategory({{ $node->category->id }})"
            class="min-w-0 flex-1 truncate text-left text-sm {{ $isSelected ? 'font-semibold text-primary-600' : ($isHidden ? 'text-gray-400 italic' : 'text-gray-700 dark:text-gray-200') }}"
        >
            {{ $label }}
        </button>

        <span
            class="shrink-0 whitespace-nowrap text-xs text-gray-400"
            title="Власних / з підкатегоріями (різні товари, без урахування повторів)"
        >
            {{ $node->ownCount }} / {{ $node->subtreeCount }}
        </span>

        @if ($isHidden)
            <span
                class="fi-badge shrink-0 rounded bg-gray-100 px-1 text-[10px] uppercase text-gray-500 dark:bg-gray-700 dark:text-gray-300"
                title="Прихована категорія (is_active = false)"
            >
                прихована
            </span>
        @endif

        @unless ($hasUk)
            <span
                class="fi-badge shrink-0 rounded bg-warning-100 px-1 text-[10px] uppercase text-warning-700 dark:bg-warning-500/10 dark:text-warning-400"
                title="Немає рядка перекладу locale=uk"
            >
                uk?
            </span>
        @endunless
    </div>

    @if (count($node->children))
        <ul x-show="open" class="ml-4 space-y-0.5 border-l border-gray-100 pl-2 dark:border-gray-700">
            @foreach ($node->children as $child)
                @include('filament.rental.catalogue.tree-node', ['node' => $child, 'selectedCategoryId' => $selectedCategoryId])
            @endforeach
        </ul>
    @endif
</li>
