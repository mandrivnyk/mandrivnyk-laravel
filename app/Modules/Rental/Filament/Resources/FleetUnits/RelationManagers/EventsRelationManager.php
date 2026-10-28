<?php

namespace App\Modules\Rental\Filament\Resources\FleetUnits\RelationManagers;

use App\Modules\Rental\ShopTime;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * P-103 / ADR 0013: the journal of a unit, read-only. Who issued, received and inspected it,
 * and when. Nothing here creates or edits an event: they are written only by the three actions.
 */
class EventsRelationManager extends RelationManager
{
    protected static string $relationship = 'events';

    protected static ?string $title = 'Журнал';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('actor'))
            ->defaultSort('occurred_at', 'desc')
            ->columns([
                TextColumn::make('occurred_at')->label('Коли')->dateTime()->timezone(ShopTime::zone()),
                TextColumn::make('type')->label('Подія')->badge()->formatStateUsing(fn ($state) => $state?->label()),
                TextColumn::make('actor.name')->label('Хто')->placeholder('без актора'),
                TextColumn::make('from_status')->label('Було')->formatStateUsing(fn ($state) => $state?->label())->placeholder('—'),
                TextColumn::make('to_status')->label('Стало')->formatStateUsing(fn ($state) => $state?->label()),
                TextColumn::make('note')->label('Примітка')->placeholder('—'),
            ]);
    }
}
