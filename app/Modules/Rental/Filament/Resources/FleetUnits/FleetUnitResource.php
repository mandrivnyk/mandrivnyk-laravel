<?php

namespace App\Modules\Rental\Filament\Resources\FleetUnits;

use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\CreateFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\EditFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\ListFleetUnits;
use App\Modules\Rental\Fleet\HistoricalPeak;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * docs/tasks/P-101-fleet-register.md: the register of physical units, filled
 * by a person. Status of a new unit is `ready`; the only status change here is
 * the write-off. Next to every model the screen shows how many of it were
 * booked at once on the busiest day in history (`HistoricalPeak`): a hint, and
 * nothing is ever created from it.
 */
class FleetUnitResource extends Resource
{
    protected static ?string $model = FleetUnit::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?string $navigationLabel = 'Парк одиниць';

    protected static ?string $modelLabel = 'одиниця парку';

    protected static ?string $pluralModelLabel = 'парк одиниць';

    /**
     * Name of a model as the catalogue admin shows it: ru, else uk.
     */
    public static function productName(CatalogueProduct $product): string
    {
        return $product->translations->firstWhere('locale', 'ru')?->name
            ?? $product->translations->firstWhere('locale', 'uk')?->name
            ?? $product->slug;
    }

    public static function peakHint(?int $peak): string
    {
        return $peak === null
            ? 'В історії бронювань цієї моделі не було.'
            : "В історії одночасно було зайнято до {$peak} од. Це підказка, а не наявність: введіть скільки є зараз.";
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('catalogue_product_id')
                ->label('Модель')
                ->options(function (): array {
                    $peaks = app(HistoricalPeak::class)->all();

                    return CatalogueProduct::query()->with('translations')->orderBy('id')->get()
                        ->mapWithKeys(fn (CatalogueProduct $p) => [
                            $p->id => static::productName($p).(isset($peaks[$p->id]) ? " — в історії до {$peaks[$p->id]} од." : ''),
                        ])
                        ->all();
                })
                ->searchable()
                ->required()
                ->live()
                ->disabledOn('edit'),
            Text::make(fn ($get): string => $get('catalogue_product_id')
                ? static::peakHint(app(HistoricalPeak::class)->all()[(int) $get('catalogue_product_id')] ?? null)
                : 'Оберіть модель: тут з\'явиться підказка з історії.'),
            TextInput::make('inventory_no')
                ->label('Інвентарний номер')
                ->trim()
                ->required()
                ->maxLength(255)
                ->unique(
                    table: 'fleet_units',
                    column: 'inventory_no',
                    ignoreRecord: true,
                ),
            TextInput::make('size')
                ->label('Розмір')
                ->helperText('Лише якщо розмір є. Порожнє поле означає «розміру немає».')
                ->trim()
                ->maxLength(255)
                ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? $state : null),
            Select::make('current_location_id')
                ->label('Поточне розташування')
                ->options(fn (): array => Location::query()->orderBy('id')->pluck('name', 'id')->all())
                ->required(),
            TextInput::make('condition_note')
                ->label('Примітка про стан')
                ->maxLength(255),
            DatePicker::make('acquired_at')
                ->label('Дата придбання')
                ->required(),
        ]);
    }

    /**
     * The one status change allowed here. Hidden once done.
     */
    public static function writeOffAction(): Action
    {
        return Action::make('writeOff')
            ->label('Списати')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Списати одиницю?')
            ->modalDescription('Статус стане «списано». Повернути його з цього екрана не можна.')
            ->visible(fn (FleetUnit $record): bool => $record->status !== FleetUnitStatus::WrittenOff)
            ->authorize('update')
            ->action(fn (FleetUnit $record) => $record->update(['status' => FleetUnitStatus::WrittenOff]));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['product.translations', 'currentLocation']))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('product')
                    ->toggleable()
                    ->label('Модель')
                    ->state(fn (FleetUnit $record): string => static::productName($record->product)),
                TextColumn::make('peak')
                    ->toggleable()
                    ->label('В історії до, од.')
                    ->state(fn (FleetUnit $record): ?int => app(HistoricalPeak::class)->all()[$record->catalogue_product_id] ?? null),
                TextColumn::make('inventory_no')
                    ->label('Інв. номер')
                    ->searchable(),
                TextColumn::make('size')
                    ->toggleable()
                    ->label('Розмір')
                    ->placeholder('немає'),
                TextColumn::make('currentLocation.name')
                    ->toggleable()
                    ->label('Розташування'),
                TextColumn::make('status')
                    ->toggleable()
                    ->label('Статус')
                    ->badge(),
                TextColumn::make('acquired_at')
                    ->toggleable()
                    ->label('Придбано')
                    ->date(),
            ])
            ->recordActions([
                EditAction::make(),
                static::writeOffAction(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFleetUnits::route('/'),
            'create' => CreateFleetUnit::route('/create'),
            'edit' => EditFleetUnit::route('/{record}/edit'),
        ];
    }
}
