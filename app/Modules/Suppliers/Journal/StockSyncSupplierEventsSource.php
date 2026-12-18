<?php

namespace App\Modules\Suppliers\Journal;

use App\Access\Journal\JournalEntry;
use App\Access\Journal\JournalSource;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\Models\StockSyncSupplierEvent;

/** P-523: the journal of supplier credentials for the screen of journals. A line says which fields, never a value. */
final class StockSyncSupplierEventsSource implements JournalSource
{
    public function key(): string
    {
        return 'suppliers';
    }

    public function tab(): string
    {
        return __('Постачальники');
    }

    public function model(): string
    {
        return StockSyncSupplierEvent::class;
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
        return [
            StockSyncSupplierEvent::REPLACED => __('Доступи замінено'),
            StockSyncSupplierEvent::ERASED => __('Доступи стерто'),
            StockSyncSupplierEvent::DELETED => __('Профіль видалено'),
        ];
    }

    public function searchColumns(): array
    {
        return ['note', 'profile_code'];
    }

    public function entries(array $ids): array
    {
        $events = StockSyncSupplierEvent::query()->with('actor')->whereKey($ids)->get();
        $profiles = StockSyncSupplier::query()->whereIn('code', $events->pluck('profile_code')->unique())->get()->keyBy('code');

        $out = [];
        foreach ($events as $event) {
            $profile = $profiles[$event->profile_code] ?? null;
            $out[$event->id] = new JournalEntry(
                $this->key(), $event->id, $event->occurred_at,
                $event->actorLabel(), $event->actor !== null,
                $profile === null ? __('Профіль «:name» (вже видалений)', ['name' => $event->profile_code]) : __('Профіль «:name»', ['name' => $profile->name]),
                $profile === null ? null : StockSyncSupplierResource::getUrl('edit', ['record' => $profile]),
                (string) $event->note,
                $this->kinds()[$event->type] ?? $event->type,
            );
        }

        return $out;
    }
}
