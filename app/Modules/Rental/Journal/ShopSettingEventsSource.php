<?php

namespace App\Modules\Rental\Journal;

use App\Access\Journal\JournalEntry;
use App\Access\Journal\JournalSource;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Models\RentalShopSettingEvent;

/** P-280: the journal of the rental settings (P-277) for the screen of journals; its subject is the one settings page. */
final class ShopSettingEventsSource implements JournalSource
{
    public function key(): string
    {
        return 'settings';
    }

    public function tab(): string
    {
        return __('Налаштування');
    }

    public function model(): string
    {
        return RentalShopSettingEvent::class;
    }

    public function importedCondition(): ?string
    {
        return null;
    }

    public function kindColumn(): ?string
    {
        return null;
    }

    public function kinds(): array
    {
        return [];
    }

    public function searchColumns(): array
    {
        return ['note'];
    }

    public function entries(array $ids): array
    {
        $out = [];
        foreach (RentalShopSettingEvent::query()->with('actor')->whereKey($ids)->get() as $event) {
            $out[$event->id] = new JournalEntry(
                $this->key(), $event->id, $event->occurred_at,
                $event->actorLabel(), $event->actor !== null,
                __('Налаштування прокату'), ShopSettings::getUrl(), (string) $event->note, '—',
            );
        }

        return $out;
    }
}
