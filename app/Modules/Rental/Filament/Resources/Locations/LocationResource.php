<?php

namespace App\Modules\Rental\Filament\Resources\Locations;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\Locations\Pages\CreateLocation;
use App\Modules\Rental\Filament\Resources\Locations\Pages\EditLocation;
use App\Modules\Rental\Filament\Resources\Locations\Pages\ListLocations;
use App\Modules\Rental\Models\Location;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class LocationResource extends Resource
{
    protected static ?string $model = Location::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?string $navigationLabel = 'Локації';

    protected static ?string $modelLabel = 'локація';

    protected static ?string $pluralModelLabel = 'локації';

    /**
     * docs/architecture/rental-schema.md, "Локації": role determines the
     * availability rule (ADR 0012). Card task item 1 names name/role/active
     * as the essentials; code and address are included too because they are
     * NOT NULL columns on the table.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('code')
                    ->label('Код')
                    ->required(),
                TextInput::make('name')
                    ->label('Назва')
                    ->required(),
                Select::make('role')
                    ->label('Роль')
                    ->options([
                        LocationRole::Customer->value => 'Клієнтська (видача/повернення/продаж)',
                        LocationRole::Storage->value => 'Лише зберігання',
                    ])
                    ->required(),
                TextInput::make('address')
                    ->label('Адреса')
                    ->required(),
                Toggle::make('is_active')
                    ->label('Активна'),
                TextInput::make('legacy_id')
                    ->label('ID у легасі')
                    ->numeric()
                    ->disabled()
                    ->dehydrated(false),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label('Код')
                    ->searchable(),
                TextColumn::make('name')
                    ->label('Назва')
                    ->searchable(),
                TextColumn::make('role')
                    ->label('Роль')
                    ->badge()
                    ->searchable(),
                TextColumn::make('address')
                    ->label('Адреса')
                    ->searchable(),
                IconColumn::make('is_active')
                    ->label('Активна')
                    ->boolean(),
                TextColumn::make('legacy_id')
                    ->label('ID у легасі')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Створено')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Оновлено')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLocations::route('/'),
            'create' => CreateLocation::route('/create'),
            'edit' => EditLocation::route('/{record}/edit'),
        ];
    }
}
