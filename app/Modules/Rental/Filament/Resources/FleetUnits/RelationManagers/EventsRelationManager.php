<?php

namespace App\Modules\Rental\Filament\Resources\FleetUnits\RelationManagers;

use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\ShopTime;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * P-103 / ADR 0013: the journal of a unit, read-only. Who issued, received and inspected it,
 * and when. Nothing here creates or edits an event: they are written only by the three actions.
 */
class EventsRelationManager extends RelationManager
{
    protected static string $relationship = 'events';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Журнал');
    }

    // P-551: without these Filament names the empty list after the model class ("Не знайдено fleet unit events").
    public static function getModelLabel(): string
    {
        return __('запис журналу');
    }

    public static function getPluralModelLabel(): string
    {
        return __('записи журналу');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('actor'))
            ->emptyStateHeading(__('У журналі ще немає записів'))
            ->defaultSort('occurred_at', 'desc')
            ->columns([
                TextColumn::make('occurred_at')->label(fn () => __('Коли'))->dateTime()->timezone(ShopTime::zone()),
                TextColumn::make('type')->label(fn () => __('Подія'))->badge()->formatStateUsing(fn ($state) => $state?->label()),
                TextColumn::make('actor.name')->label(fn () => __('Хто'))->placeholder(__('без актора')),
                // P-551: an edit of the card changes no state, so its status columns say nothing; what changed is in the note.
                TextColumn::make('from_status')->label(fn () => __('Було'))->formatStateUsing(fn ($state) => $state?->label())->placeholder('—'),
                TextColumn::make('to_status')->label(fn () => __('Стало'))
                    ->formatStateUsing(fn ($state, $record) => $record->type === FleetUnitEventType::Edited ? '—' : $state?->label()),
                TextColumn::make('note')->label(fn () => __('Примітка'))->placeholder('—'),
            ]);
    }
}
