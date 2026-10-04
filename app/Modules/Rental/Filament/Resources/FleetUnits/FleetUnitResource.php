<?php

namespace App\Modules\Rental\Filament\Resources\FleetUnits;

use App\Modules\Rental\Actions\InspectUnit;
use App\Modules\Rental\Actions\TransitionUnit;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\CreateFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\EditFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\ListFleetUnits;
use App\Modules\Rental\Filament\Resources\FleetUnits\RelationManagers\EventsRelationManager;
use App\Modules\Rental\Fleet\HistoricalPeak;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rule;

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

    /** P-117: said inside the open list when no model is tracked at all: a first start, not a broken search. */
    public const NO_TRACKED_MODELS = 'Моделей, за якими стежимо поштучно, ще немає, тому вибирати нічого. Увімкніть «стежимо поштучно» на картці товару в каталозі, потім повертайтеся сюди й заводьте одиниці.';

    /** The message the open list of models shows when it has nothing to offer. */
    public static function emptyModelListMessage(): string
    {
        return CatalogueProduct::query()->where('tracks_units', true)->exists()
            ? __('filament-forms::components.select.no_search_results_message')
            : self::NO_TRACKED_MODELS;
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

                    return CatalogueProduct::query()->where('tracks_units', true)->with('translations')->orderBy('id')->get()
                        ->mapWithKeys(fn (CatalogueProduct $p) => [
                            $p->id => static::productName($p).(isset($peaks[$p->id]) ? " — в історії до {$peaks[$p->id]} од." : ''),
                        ])
                        ->all();
                })
                ->helperText('Лише моделі, за якими стежимо поштучно (прапорець на картці товару). Решті одиниці не заводяться: там кількість вводять числом.')
                ->searchable()
                ->noOptionsMessage(fn (): string => static::emptyModelListMessage())
                ->noSearchResultsMessage(fn (): string => static::emptyModelListMessage())
                ->required()
                ->rule(Rule::exists('catalogue_products', 'id')->where('tracks_units', 1))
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
                ->helperText('Лише якщо дата відома. Порожнє поле означає «невідомо», а не сьогодні.')
                ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? $state : null),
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
            ->action(fn (FleetUnit $record) => app(TransitionUnit::class)($record, FleetUnitStatus::WrittenOff, auth()->user()));
    }

    /**
     * P-103 / ADR 0011: the inspection. A person picks the result; only `ready` puts the unit back
     * into circulation. Hidden on a written-off unit: that status does not come back from here.
     */
    public static function inspectAction(): Action
    {
        return Action::make('inspect')
            ->label('Оглянути')
            ->visible(fn (FleetUnit $record): bool => $record->status !== FleetUnitStatus::WrittenOff)
            ->authorize('inspect')
            ->modalHeading('Огляд одиниці')
            ->modalDescription('Лише «готово» повертає одиницю в обіг. Решта лишає її поза видачею.')
            ->schema([
                Select::make('result')
                    ->label('Результат огляду')
                    ->options(collect(FleetUnitStatus::cases())->mapWithKeys(fn (FleetUnitStatus $s) => [$s->value => $s->value])->all())
                    ->required(),
                Textarea::make('note')->label('Примітка')->maxLength(255),
            ])
            ->action(function (FleetUnit $record, array $data): void {
                app(InspectUnit::class)($record, FleetUnitStatus::from($data['result']), auth()->user(), filled($data['note'] ?? null) ? $data['note'] : null);

                Notification::make()->title('Огляд записано')->success()->send();
            });
    }

    public static function getRelations(): array
    {
        return [EventsRelationManager::class];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['product.translations', 'currentLocation'])->withExists([
                'occupancies as is_out' => fn ($q) => $q->where('cause', 'booking')->whereNotNull('actual_from')->whereNull('actual_to'),
            ]))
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
                TextColumn::make('is_out')
                    ->toggleable()
                    ->label('На руках')
                    ->formatStateUsing(fn ($state): string => $state ? 'так, ще не оглянута' : 'ні'),
                TextColumn::make('acquired_at')
                    ->toggleable()
                    ->label('Придбано')
                    ->date(),
            ])
            ->recordActions([
                EditAction::make(),
                static::inspectAction(),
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
