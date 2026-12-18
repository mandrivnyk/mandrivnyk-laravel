<?php

namespace App\Modules\Rental\Journal;

use App\Access\Journal\JournalEntry;
use App\Access\Journal\JournalSource;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueEvent;
use App\Modules\Rental\Models\CatalogueProduct;

/**
 * P-280: the journal of the catalogue (P-279) for the screen of journals. It keeps field, label and
 * values, not a sentence: the sentence is {@see CatalogueEvent::sentence()}. It has NO foreign key to the
 * product on purpose, so that the line "removed" outlives the product: the subject is therefore read by
 * its stored title, and a link is made only if the row still exists.
 */
final class CatalogueEventsSource implements JournalSource
{
    public function key(): string
    {
        return 'catalogue';
    }

    public function tab(): string
    {
        return __('Каталог');
    }

    public function model(): string
    {
        return CatalogueEvent::class;
    }

    public function importedCondition(): ?string
    {
        return null;
    }

    public function kindColumn(): ?string
    {
        return 'type';
    }

    public function kinds(): array
    {
        return [CatalogueEvent::CREATED => __('Створено'), CatalogueEvent::UPDATED => __('Змінено'), CatalogueEvent::DELETED => __('Видалено')];
    }

    public function searchColumns(): array
    {
        return ['subject_label', 'label', 'field', 'old_value', 'new_value'];
    }

    public function entries(array $ids): array
    {
        $events = CatalogueEvent::query()->with('actor')->whereKey($ids)->get();
        $products = CatalogueProduct::query()->whereKey($events->where('subject', CatalogueEvent::PRODUCT)->pluck('subject_id')->unique())->pluck('id')->flip();
        $categories = CatalogueCategory::query()->whereKey($events->where('subject', CatalogueEvent::CATEGORY)->pluck('subject_id')->unique())->pluck('id')->flip();

        $out = [];
        foreach ($events as $event) {
            $category = $event->subject === CatalogueEvent::CATEGORY;
            $exists = $category ? $categories->has($event->subject_id) : $products->has($event->subject_id);
            $title = ($category ? __('Категорія').' ' : __('Товар').' ').($event->subject_label ?? '№'.$event->subject_id);
            if (! $exists && $event->type !== CatalogueEvent::DELETED) {
                $title .= ' '.__('(вже видалено)');
            }
            $url = ! $exists ? null : ($category
                ? CatalogueCategoryResource::getUrl('edit', ['record' => $event->subject_id])
                : CatalogueProductResource::getUrl('edit', ['record' => $event->subject_id]));

            $out[$event->id] = new JournalEntry(
                $this->key(), $event->id, $event->occurred_at,
                $event->actorLabel(), $event->actor !== null,
                $title, $url, $event->sentence(), $this->kinds()[$event->type] ?? $event->type,
            );
        }

        return $out;
    }
}
