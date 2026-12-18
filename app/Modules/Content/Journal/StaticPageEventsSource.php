<?php

namespace App\Modules\Content\Journal;

use App\Access\Journal\JournalEntry;
use App\Access\Journal\JournalSource;
use App\Modules\Content\Filament\Resources\StaticPages\StaticPageResource;
use App\Modules\Content\Models\StaticPageEvent;

/** P-550: the journal of static pages for the screen of journals. A line says which fields, never a text. */
final class StaticPageEventsSource implements JournalSource
{
    public function key(): string
    {
        return 'pages';
    }

    public function tab(): string
    {
        return __('Сторінки');
    }

    public function model(): string
    {
        return StaticPageEvent::class;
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
        return [StaticPageEvent::EDITED => __('Сторінку змінено')];
    }

    public function searchColumns(): array
    {
        return ['note', 'page_label'];
    }

    public function entries(array $ids): array
    {
        $out = [];
        foreach (StaticPageEvent::query()->with(['actor', 'page'])->whereKey($ids)->get() as $event) {
            $out[$event->id] = new JournalEntry(
                $this->key(), $event->id, $event->occurred_at,
                $event->actorLabel(), $event->actor !== null,
                $event->page === null ? __('Сторінка «:label» (вже видалена)', ['label' => $event->page_label]) : __('Сторінка «:label»', ['label' => $event->page_label]),
                $event->page === null ? null : StaticPageResource::getUrl('edit', ['record' => $event->page]),
                (string) $event->note,
                $this->kinds()[$event->type] ?? $event->type,
            );
        }

        return $out;
    }
}
