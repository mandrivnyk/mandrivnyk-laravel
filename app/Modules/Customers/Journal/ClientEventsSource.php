<?php

namespace App\Modules\Customers\Journal;

use App\Access\Journal\JournalEntry;
use App\Access\Journal\JournalSource;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Models\ClientEvent;

/**
 * P-280: the journal of clients (P-278) for the screen of journals. It keeps field and values, not a
 * sentence: the sentence is {@see ClientEvent::sentence()}, so this source does not touch a `note`.
 */
final class ClientEventsSource implements JournalSource
{
    public function key(): string
    {
        return 'clients';
    }

    public function tab(): string
    {
        return __('Клієнти');
    }

    public function model(): string
    {
        return ClientEvent::class;
    }

    public function importedCondition(): ?string
    {
        return null;
    }

    public function kindColumn(): ?string
    {
        return 'field';
    }

    public function kinds(): array
    {
        return array_combine(array_keys(ClientEvent::FIELDS), array_map(ClientEvent::fieldLabel(...), array_keys(ClientEvent::FIELDS)));
    }

    public function searchColumns(): array
    {
        return ['old_value', 'new_value'];
    }

    public function entries(array $ids): array
    {
        $out = [];
        foreach (ClientEvent::query()->with(['actor', 'client:id,name'])->whereKey($ids)->get() as $event) {
            $out[$event->id] = new JournalEntry(
                $this->key(), $event->id, $event->occurred_at,
                $event->actorLabel(), $event->actor !== null,
                $event->client === null ? __('Клієнт вже видалений') : __('Клієнт :name', ['name' => $event->client->name ?: __('без імені')]),
                $event->client === null ? null : ClientResource::getUrl('view', ['record' => $event->client->id]),
                $event->sentence(), ClientEvent::fieldLabel($event->field),
            );
        }

        return $out;
    }
}
