<?php

namespace App\Modules\Rental\Filament\Resources\FleetUnits;

use App\Filament\Resources\SentenceCaseResource;
use App\Modules\Rental\Actions\InspectUnit;
use App\Modules\Rental\Actions\ReinstateUnit;
use App\Modules\Rental\Actions\TransitionUnit;
use App\Modules\Rental\Catalogue\VariantsBlockPresenter;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\CreateFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\EditFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\ListFleetUnits;
use App\Modules\Rental\Filament\Resources\FleetUnits\RelationManagers\EventsRelationManager;
use App\Modules\Rental\Fleet\HistoricalPeak;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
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
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * docs/tasks/P-101-fleet-register.md: the register of physical units, filled
 * by a person. Status of a new unit is `ready`; the only status change here is
 * the write-off. Next to every model the screen shows how many of it were
 * booked at once on the busiest day in history (`HistoricalPeak`): a hint, and
 * nothing is ever created from it.
 *
 * P-238: the `->authorize()` of the row actions is not the only door today (`viewAny` is the same predicate and
 * Filament re-checks it on each request); it is the one that applies the day a policy method parts from `viewAny`.
 * Proved by FleetUnitActionsAskThePolicyTest.
 */
class FleetUnitResource extends SentenceCaseResource
{
    protected static ?string $model = FleetUnit::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?string $navigationLabel = 'Парк одиниць';

    protected static ?string $modelLabel = 'одиницю парку';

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
            Select::make('catalogue_product_variant_id')
                ->label('Варіант')
                ->helperText('Яким варіантом каталогу є ця одиниця (колір, розмір, версія). З цього складається вибір на сайті. Порожнє поле означає «не названо».')
                ->options(fn ($get): array => static::variantOptions((int) $get('catalogue_product_id')))
                ->placeholder('не названо')
                ->live()
                ->nullable()
                ->rule(fn ($get) => Rule::exists('catalogue_product_variants', 'id')->where('catalogue_product_id', (int) $get('catalogue_product_id')))
                ->dehydrateStateUsing(fn ($state): ?int => filled($state) ? (int) $state : null),
            TextInput::make('size')
                ->label('Розмір (нотатка обліку)')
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
     * P-538: the variants of THIS product, each under the label the storefront uses (one assembler, P-40).
     *
     * @return array<int, string>
     */
    public static function variantOptions(int $productId): array
    {
        if ($productId <= 0) {
            return [];
        }

        return CatalogueProductVariant::query()->where('catalogue_product_id', $productId)->with('translations')
            ->orderBy('sort')->orderBy('id')->get()
            ->mapWithKeys(fn (CatalogueProductVariant $v): array => [
                $v->id => VariantsBlockPresenter::variantColumnLabel($v, 'uk') ?? ('№ '.$v->id),
            ])->all();
    }

    /**
     * Written off by a person, with a confirmation. Hidden once done; the way back is
     * {@see self::reinstateAction()} (P-190).
     */
    public static function writeOffAction(): Action
    {
        return Action::make('writeOff')
            ->label('Списати')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Списати одиницю?')
            ->modalDescription('Статус стане «списано». Помилку можна виправити дією «Повернути в парк», вона вимагає причини і лишає запис у журналі.')
            ->visible(fn (FleetUnit $record): bool => $record->status !== FleetUnitStatus::WrittenOff)
            ->authorize('update')
            ->action(fn (FleetUnit $record) => app(TransitionUnit::class)($record, FleetUnitStatus::WrittenOff, auth()->user()));
    }

    /**
     * P-103 / ADR 0011: the inspection. A person picks the result; only `ready` puts the unit back
     * into circulation. Hidden on a written-off unit: that one leaves the write-off only by
     * {@see self::reinstateAction()}, never through an inspection (P-190).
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
                    ->options(FleetUnitStatus::options())
                    ->required(),
                Textarea::make('note')->label('Примітка')->maxLength(255),
            ])
            ->action(function (FleetUnit $record, array $data): void {
                app(InspectUnit::class)($record, FleetUnitStatus::from($data['result']), auth()->user(), filled($data['note'] ?? null) ? $data['note'] : null);

                Notification::make()->title('Огляд записано')->success()->send();
            });
    }

    /**
     * P-190: the way out of the write-off. Not a transition between states but a correction with a
     * named reason, recorded as its own event type with the actor. Visible only on a written-off
     * unit; the unit lands in {@see ReinstateUnit::RETURNS_TO}, not in `ready`.
     */
    public static function reinstateAction(): Action
    {
        return Action::make('reinstate')
            ->label('Повернути в парк')
            ->color('warning')
            ->visible(fn (FleetUnit $record): bool => $record->status === FleetUnitStatus::WrittenOff)
            ->authorize('reinstate')
            ->modalHeading('Повернути списану одиницю в парк?')
            ->modalDescription('Статус стане «'.ReinstateUnit::RETURNS_TO->label().'»: у видачу одиниця потрапить лише після огляду. Причина піде в журнал.')
            ->schema([
                Textarea::make('reason')
                    ->label('Причина повернення')
                    ->helperText('Наприклад: списали помилково, або річ знайшлася.')
                    ->trim()
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (FleetUnit $record, array $data): void {
                app(ReinstateUnit::class)($record, auth()->user(), $data['reason']);

                Notification::make()->title('Одиницю повернуто в парк')->success()->send();
            });
    }

    public static function getRelations(): array
    {
        return [EventsRelationManager::class];
    }

    /**
     * P-160: the model and its historical peak are values of the model, not of the thing, so they
     * stand once in the group heading instead of in every row. The group is not collapsible: the
     * rows are what people work by. The count is the units of the model in the park, written
     * off ones excluded (P-161), whatever the search or the filters narrow the rows to; it is read in one
     * query for the whole screen, not one per group.
     *
     * P-161: the heading names what the number is counted over, "в парку", so that under a search
     * "Omega — в парку 5 од." over one row reads as "the model has five", not "five were found".
     * A written-off unit is not in the park, so it is not counted (a decision, pinned by a test).
     * A group that crosses a page boundary prints its heading on both pages, each time with the
     * whole-register number: the count is of the model, not of the rows on the page.
     */
    public static function modelGroup(): Group
    {
        $counts = null;
        // P-172: "in the park" (owner's decision 2026-10-09) is every unit we own EXCEPT the
        // written off. Ready, cleaning, recompleting and repair all count: they are temporary
        // states, the thing has not gone anywhere, it is only not issued today. "How many can be
        // issued now" is another question and is not asked on this screen. Each state is pinned
        // by its own case in FleetUnitResourceTest::test_the_park_number_counts_a_unit_by_its_state.
        $count = function (int $productId) use (&$counts): int {
            $counts ??= FleetUnit::query()->where('status', '!=', FleetUnitStatus::WrittenOff->value)->selectRaw('catalogue_product_id, count(*) as units')->groupBy('catalogue_product_id')->pluck('units', 'catalogue_product_id')->all();

            return (int) ($counts[$productId] ?? 0);
        };

        return Group::make('catalogue_product_id')
            ->label('Модель')
            ->getTitleFromRecordUsing(fn (FleetUnit $record): string => static::productName($record->product).' — в парку '.$count($record->catalogue_product_id).' од.')
            ->getDescriptionFromRecordUsing(function (FleetUnit $record): string {
                $peak = app(HistoricalPeak::class)->all()[$record->catalogue_product_id] ?? null;

                return $peak === null ? 'В історії бронювань не було' : "В історії до {$peak} од.";
            })
            ->orderQueryUsing(fn (Builder $query, string $direction) => $query
                ->orderBy(
                    DB::table('catalogue_product_translations as t')
                        ->selectRaw("coalesce(max(case when t.locale = 'ru' then t.name end), max(case when t.locale = 'uk' then t.name end), (select slug from catalogue_products p where p.id = fleet_units.catalogue_product_id))")
                        ->whereColumn('t.catalogue_product_id', 'fleet_units.catalogue_product_id'),
                    $direction,
                )
                ->orderBy('fleet_units.catalogue_product_id', $direction));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['product.translations', 'variant.translations', 'currentLocation'])->withExists([
                'occupancies as is_out' => fn ($q) => $q->where('cause', 'booking')->whereNotNull('actual_from')->whereNull('actual_to'),
            ]))
            ->groups([static::modelGroup()])
            ->defaultGroup('catalogue_product_id')
            ->groupingSettingsHidden()
            ->defaultSort('id')
            ->columns([
                TextColumn::make('inventory_no')
                    ->label('Інв. номер')
                    ->searchable(),
                TextColumn::make('variant_label')
                    ->label('Варіант')
                    ->state(fn (FleetUnit $record): ?string => $record->variant === null ? null : (VariantsBlockPresenter::variantColumnLabel($record->variant, 'uk') ?? ('№ '.$record->variant->id)))
                    ->placeholder('не названо')
                    ->toggleable(),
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
                    ->formatStateUsing(fn (FleetUnitStatus $state): string => $state->label())
                    ->badge(),
                TextColumn::make('is_out')
                    ->toggleable()
                    ->label('На руках')
                    ->formatStateUsing(fn ($state): string => $state ? 'так, ще не оглянута' : 'ні'),
                TextColumn::make('acquired_at')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->label('Придбано')
                    ->date(),
            ])
            ->recordActions([
                EditAction::make(),
                static::inspectAction(),
                static::writeOffAction(),
                static::reinstateAction(),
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
