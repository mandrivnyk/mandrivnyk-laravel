<?php

namespace App\Modules\Rental\Filament\Resources\Locations;

use App\Filament\Resources\SentenceCaseResource;
use App\Modules\Rental\Deletion\DeletionGuard;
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
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

class LocationResource extends SentenceCaseResource
{
    protected static ?string $model = Location::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?string $navigationLabel = 'Локації';

    /** P-153: the setup group of the menu; the address and the access are unchanged. */
    protected static string|\UnitEnum|null $navigationGroup = 'Наладка';

    protected static ?int $navigationSort = 891;

    protected static ?string $modelLabel = 'локацію';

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
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('name')
                    ->label('Назва')
                    ->searchable(),
                TextColumn::make('role')
                    ->label('Роль')
                    ->badge()
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('address')
                    ->label('Адреса')
                    ->searchable()
                    ->toggleable(),
                IconColumn::make('is_active')
                    ->label('Активна')
                    ->boolean()
                    ->toggleable(),
                TextColumn::make('legacy_id')
                    ->label('ID у легасі')
                    ->numeric()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label('Створено')
                    ->dateTime()->timezone(\App\Modules\Rental\ShopTime::zone())
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Оновлено')
                    ->dateTime()->timezone(\App\Modules\Rental\ShopTime::zone())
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
                    static::deleteBulkAction(),
                ]),
            ]);
    }

    /**
     * docs/tasks/P-24-delete-guards.md's rule for mass actions (from
     * P-09): reports how many were deleted and how many skipped, and why.
     */
    protected static function deleteBulkAction(): DeleteBulkAction
    {
        return DeleteBulkAction::make()
            ->action(function (EloquentCollection $records): void {
                $result = DeletionGuard::deleteMany(
                    $records,
                    fn (Location $location) => DeletionGuard::forLocation($location),
                );

                Notification::make()
                    ->title('Видалення локацій')
                    ->body($result->sentence())
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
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
