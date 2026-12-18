<?php

namespace App\Modules\Rental\Filament\Resources\FleetUnits;

use App\Filament\Resources\SentenceCaseResource;
use App\Modules\Rental\Actions\InspectUnit;
use App\Modules\Rental\Actions\ReinstateUnit;
use App\Modules\Rental\Actions\TransitionUnit;
use App\Modules\Rental\Catalogue\RentalChoiceSource;
use App\Modules\Rental\Catalogue\VariantLanguageGap;
use App\Modules\Rental\Catalogue\VariantsBlockPresenter;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\CreateFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\EditFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\ListFleetUnits;
use App\Modules\Rental\Filament\Resources\FleetUnits\RelationManagers\EventsRelationManager;
use App\Modules\Rental\Fleet\HistoricalPeak;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Support\LocalizedName;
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
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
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

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Парк одиниць');
    }

    public static function getModelLabel(): string
    {
        return __('одиницю парку');
    }

    public static function getPluralModelLabel(): string
    {
        return __('парк одиниць');
    }

    /**
     * Name of a model as the catalogue admin shows it: ru, else uk.
     */
    public static function productName(CatalogueProduct $product): string
    {
        return LocalizedName::of($product->translations) ?? $product->slug;
    }

    /** P-117: said inside the open list when no model is tracked at all: a first start, not a broken search. */
    public const NO_TRACKED_MODELS = 'Моделей, за якими стежимо поштучно, ще немає, тому вибирати нічого. Увімкніть «стежимо поштучно» на картці товару в каталозі, потім повертайтеся сюди й заводьте одиниці.';

    /** The message the open list of models shows when it has nothing to offer. */
    public static function emptyModelListMessage(): string
    {
        return CatalogueProduct::query()->where('tracks_units', true)->exists()
            ? __('filament-forms::components.select.no_search_results_message')
            : __(self::NO_TRACKED_MODELS);
    }

    public static function peakHint(?int $peak): string
    {
        return $peak === null
            ? __('В історії бронювань цієї моделі не було.')
            : __('В історії одночасно було зайнято до :peak од. Це підказка, а не наявність: введіть скільки є зараз.', ['peak' => $peak]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('catalogue_product_id')
                ->label(fn () => __('Модель'))
                ->options(function (): array {
                    $peaks = app(HistoricalPeak::class)->all();

                    return CatalogueProduct::query()->where('tracks_units', true)->with('translations')->orderBy('id')->get()
                        ->mapWithKeys(fn (CatalogueProduct $p) => [
                            $p->id => static::productName($p).(isset($peaks[$p->id]) ? ' '.__('— в історії до :peak од.', ['peak' => $peaks[$p->id]]) : ''),
                        ])
                        ->all();
                })
                ->helperText(__('Лише моделі, за якими стежимо поштучно (прапорець на картці товару). Решті одиниці не заводяться: там кількість вводять числом.'))
                ->searchable()
                ->noOptionsMessage(fn (): string => static::emptyModelListMessage())
                ->noSearchResultsMessage(fn (): string => static::emptyModelListMessage())
                ->required()
                ->rule(Rule::exists('catalogue_products', 'id')->where('tracks_units', 1))
                ->live()
                // P-545: a new model means a new list; the answer is put into the FORM only, nothing is written here.
                ->afterStateUpdated(fn ($state, $set) => $set('catalogue_product_variant_id', static::soleVariantOf((int) $state)))
                ->disabledOn('edit'),
            Text::make(fn ($get): string => $get('catalogue_product_id')
                ? static::peakHint(app(HistoricalPeak::class)->all()[(int) $get('catalogue_product_id')] ?? null)
                : __('Оберіть модель: тут зʼявиться підказка з історії.')),
            TextInput::make('inventory_no')
                ->label(fn () => __('Інвентарний номер'))
                ->trim()
                ->required()
                ->maxLength(255)
                ->unique(
                    table: 'fleet_units',
                    column: 'inventory_no',
                    ignoreRecord: true,
                ),
            Select::make('catalogue_product_variant_id')
                ->label(fn () => __('Варіант'))
                ->helperText(__('Яким варіантом каталогу є ця одиниця (колір, розмір, версія). З цього складається вибір на сайті. Порожнє поле означає «не названо».'))
                ->options(fn ($get, ?FleetUnit $record): array => static::variantOptions((int) $get('catalogue_product_id'), $record?->catalogue_product_variant_id))
                ->placeholder(__('не названо'))
                // P-545: on the edit screen the field opens already holding the only variant, but only in the form:
                // the record changes when the person presses save, not before.
                ->afterStateHydrated(function (Select $component, $state, ?FleetUnit $record): void {
                    if (blank($state)) {
                        $component->state(static::soleVariantOf((int) ($record?->catalogue_product_id ?? $component->getGetCallback()('catalogue_product_id'))));
                    }
                })
                ->live()
                ->nullable()
                ->rule(fn ($get) => Rule::exists('catalogue_product_variants', 'id')->where('catalogue_product_id', (int) $get('catalogue_product_id')))
                ->dehydrateStateUsing(fn ($state): ?int => filled($state) ? (int) $state : null),
            Text::make(fn ($get): string => static::sharingSentence((int) $get('catalogue_product_id'))),
            // P-556: what the list leaves out, and where to put it right.
            Text::make(fn ($get): string => VariantLanguageGap::unnamedSentence(static::unnamedUsedCount((int) $get('catalogue_product_id'))))
                ->visible(fn ($get): bool => static::unnamedUsedCount((int) $get('catalogue_product_id')) > 0),
            // P-547: the unit is what makes a variant visible to a customer, so the gap is said here.
            Text::make(fn ($get): string => VariantLanguageGap::variantSentence(
                filled($get('catalogue_product_variant_id')) ? CatalogueProductVariant::query()->find((int) $get('catalogue_product_variant_id')) : null,
            ))
                ->visible(fn ($get): bool => filled($get('catalogue_product_variant_id'))
                    && VariantLanguageGap::variantSentence(CatalogueProductVariant::query()->find((int) $get('catalogue_product_variant_id'))) !== ''),
            Select::make('current_location_id')
                ->label(fn () => __('Поточне розташування'))
                ->options(fn (): array => Location::query()->orderBy('id')->pluck('name', 'id')->all())
                ->required(),
            TextInput::make('condition_note')
                ->label(fn () => __('Примітка про стан'))
                ->maxLength(255),
            DatePicker::make('acquired_at')
                ->label(fn () => __('Дата придбання'))
                ->helperText(__('Лише якщо дата відома. Порожнє поле означає «невідомо», а не сьогодні.'))
                ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? $state : null),
        ]);
    }

    /**
     * P-541 (owner, 28.10): the list offers only the USED variants of THIS product (they are the
     * specimens; the new rows are what is sold new). What is already saved stays valid, and the
     * model's guard still allows any variant of the product: only what is offered is narrowed.
     * Labels are the storefront's own, told apart where two read the same ({@see self::labelsFor()}).
     *
     * @param  int|null  $savedId  the variant the unit already names: kept in the list even if it is new,
     *                             otherwise the select would show it blank and a save would drop it
     * @return array<int, string>
     */
    public static function variantOptions(int $productId, ?int $savedId = null): array
    {
        if ($productId <= 0) {
            return [];
        }

        // P-556: a variant with no label is not offered and is never kept for the sake of the saved link either: the
        // person could not read it, and the sentence beside the field says where to name it (VariantLanguageGap).
        $set = static::usedVariantsOf($productId)->filter(fn (CatalogueProductVariant $v): bool => RentalChoiceSource::isNamed($v))->values();
        if ($savedId !== null && ! $set->contains('id', $savedId)) {
            $saved = CatalogueProductVariant::query()->with('translations')
                ->where('catalogue_product_id', $productId)->find($savedId);
            if ($saved !== null && RentalChoiceSource::isNamed($saved)) {
                $set->push($saved);
            }
        }

        return static::labelsFor($set);
    }

    /** P-556: the used rows of the product that have no label at all - what the list does not offer. */
    public static function unnamedUsedCount(int $productId): int
    {
        return $productId <= 0 ? 0 : static::usedVariantsOf($productId)
            ->reject(fn (CatalogueProductVariant $v): bool => RentalChoiceSource::isNamed($v))->count();
    }

    /**
     * P-545 (owner 29.10): the variant that is the only choice, else null. Null for none and for two or more:
     * the placeholder «не названо» is not a variant and is never put into the field.
     */
    public static function soleVariantOf(int $productId): ?int
    {
        $options = static::variantOptions($productId);

        return count($options) === 1 ? array_key_first($options) : null;
    }

    /**
     * P-545: said beside the field, because a variant that selects itself hides how many units share it.
     * The two numbers: used rows of the product, and its live (not written off) units.
     */
    public static function sharingSentence(int $productId): string
    {
        if ($productId <= 0) {
            return '';
        }

        $rows = static::usedVariantsOf($productId)->count();
        $units = FleetUnit::query()->where('catalogue_product_id', $productId)
            ->where('status', '!=', FleetUnitStatus::WrittenOff->value)->count();

        return __('У цього товару б/в-рядків: :rows, живих одиниць у парку: :units.', ['rows' => $rows, 'units' => $units]);
    }

    /**
     * P-541: the list column asks this once per ROW, so the answer is memoised per product for the request -
     * one query for the page's models, never one per row (P-15, P-36, ADR 0023). `once()` keys on the captured
     * `$productId` and is flushed between tests; the copy is handed out so a caller that pushes the unit's own
     * saved variant onto it cannot poison the memo.
     *
     * @return Collection<int, CatalogueProductVariant>
     */
    private static function usedVariantsOf(int $productId): Collection
    {
        return once(fn (): Collection => CatalogueProductVariant::query()->where('catalogue_product_id', $productId)
            ->where('condition', VariantCondition::Used->value)->with('translations')
            ->orderBy('sort')->orderBy('id')->get())->collect();
    }

    /**
     * The storefront's column label, plus, ONLY for variants whose label collides with another in
     * the set, the first fact that tells them apart: the article, else the barcode (owner 28.10: every
     * variant, new or used, will carry one of the two once he has filled the catalogue in; the chain
     * therefore stops at the barcode and the price is deliberately not a tell - used rows repeat prices).
     * Until he has, a pair with neither stays alike: no internal number is invented for it, and the
     * list neither fails nor lies - it simply shows two equal lines, which is a gap in the data.
     *
     * @param  Collection<int, CatalogueProductVariant>  $variants
     * @return array<int, string> variant id => label
     */
    public static function labelsFor(Collection $variants): array
    {
        $labels = [];
        foreach ($variants as $v) {
            $labels[$v->id] = VariantsBlockPresenter::variantColumnLabel($v, 'uk') ?? ('№ '.$v->id);
        }

        foreach (array_keys(array_filter(array_count_values($labels), fn (int $n): bool => $n > 1)) as $label) {
            $group = $variants->filter(fn (CatalogueProductVariant $v): bool => $labels[$v->id] === $label);
            $facts = [
                'article' => fn (CatalogueProductVariant $v): ?string => filled(trim((string) $v->article)) ? __('арт. :value', ['value' => trim($v->article)]) : null,
                'barcode' => fn (CatalogueProductVariant $v): ?string => filled(trim((string) $v->barcode)) ? __('ШК :value', ['value' => trim($v->barcode)]) : null,
            ];
            $suffix = fn (array $kinds) => $group->mapWithKeys(fn (CatalogueProductVariant $v): array => [
                $v->id => implode(' · ', array_filter(array_map(fn (string $k): ?string => $facts[$k]($v), $kinds))),
            ]);
            $distinct = fn ($map): bool => $map->count() === $map->unique()->count();

            $chosen = null;
            foreach ([['article'], ['barcode'], ['article', 'barcode']] as $kinds) {
                if ($distinct($map = $suffix($kinds))) {
                    $chosen = $map;
                    break;
                }
            }

            // Nothing of the three tells them apart: left alike on purpose. Whether to show the internal
            // number is the owner's decision (P-541 asks for no bare "№ id"), not ours.
            if ($chosen === null) {
                continue;
            }

            foreach ($group as $v) {
                $extra = $chosen?->get($v->id) ?? '';
                $labels[$v->id] = trim($label.($extra !== '' ? ' · '.$extra : ''));
            }
        }

        return $labels;
    }

    /** The label of the unit's own variant, told apart from the offered ones where they read alike. */
    public static function variantLabelOf(FleetUnit $unit): ?string
    {
        if ($unit->variant === null) {
            return null;
        }

        $set = $unit->relationLoaded('product') && $unit->product?->relationLoaded('usedVariants')
            ? $unit->product->usedVariants->collect()
            : static::usedVariantsOf((int) $unit->catalogue_product_id);
        if (! $set->contains('id', $unit->variant->id)) {
            $set->push($unit->variant->loadMissing('translations'));
        }

        return static::labelsFor($set)[$unit->variant->id] ?? null;
    }

    /**
     * Written off by a person, with a confirmation. Hidden once done; the way back is
     * {@see self::reinstateAction()} (P-190).
     */
    public static function writeOffAction(): Action
    {
        return Action::make('writeOff')
            ->label(fn () => __('Списати'))
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('Списати одиницю?'))
            ->modalDescription(__('Статус стане «списано». Помилку можна виправити дією «Повернути в парк», вона вимагає причини і лишає запис у журналі.'))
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
            ->label(fn () => __('Оглянути'))
            ->visible(fn (FleetUnit $record): bool => $record->status !== FleetUnitStatus::WrittenOff)
            ->authorize('inspect')
            ->modalHeading(__('Огляд одиниці'))
            ->modalDescription(__('Лише «готово» повертає одиницю в обіг. Решта лишає її поза видачею.'))
            ->schema([
                Select::make('result')
                    ->label(fn () => __('Результат огляду'))
                    ->options(FleetUnitStatus::options())
                    ->required(),
                Textarea::make('note')->label(fn () => __('Примітка'))->maxLength(255),
            ])
            ->action(function (FleetUnit $record, array $data): void {
                app(InspectUnit::class)($record, FleetUnitStatus::from($data['result']), auth()->user(), filled($data['note'] ?? null) ? $data['note'] : null);

                Notification::make()->title(__('Огляд записано'))->success()->send();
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
            ->label(fn () => __('Повернути в парк'))
            ->color('warning')
            ->visible(fn (FleetUnit $record): bool => $record->status === FleetUnitStatus::WrittenOff)
            ->authorize('reinstate')
            ->modalHeading(__('Повернути списану одиницю в парк?'))
            ->modalDescription(__('Статус стане «:status»: у видачу одиниця потрапить лише після огляду. Причина піде в журнал.', ['status' => ReinstateUnit::RETURNS_TO->label()]))
            ->schema([
                Textarea::make('reason')
                    ->label(fn () => __('Причина повернення'))
                    ->helperText(__('Наприклад: списали помилково, або річ знайшлася.'))
                    ->trim()
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (FleetUnit $record, array $data): void {
                app(ReinstateUnit::class)($record, auth()->user(), $data['reason']);

                Notification::make()->title(__('Одиницю повернуто в парк'))->success()->send();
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
            ->label(fn () => __('Модель'))
            ->getTitleFromRecordUsing(fn (FleetUnit $record): string => static::productName($record->product).' '.__('— в парку :count од.', ['count' => $count($record->catalogue_product_id)]))
            ->getDescriptionFromRecordUsing(function (FleetUnit $record): string {
                $peak = app(HistoricalPeak::class)->all()[$record->catalogue_product_id] ?? null;

                return $peak === null ? __('В історії бронювань не було') : __('В історії до :peak од.', ['peak' => $peak]);
            })
            ->orderQueryUsing(fn (Builder $query, string $direction) => $query
                ->orderBy(
                    DB::table('catalogue_product_translations as t')
                        // P-670: uk first, like `productName()` above - the grouping is sorted by the
                        // words it shows, not by the ones it used to show.
                        ->selectRaw("coalesce(max(case when t.locale = 'uk' then t.name end), max(case when t.locale = 'ru' then t.name end), (select slug from catalogue_products p where p.id = fleet_units.catalogue_product_id))")
                        ->whereColumn('t.catalogue_product_id', 'fleet_units.catalogue_product_id'),
                    $direction,
                )
                ->orderBy('fleet_units.catalogue_product_id', $direction));
    }

    public static function table(Table $table): Table
    {
        return $table
            // P-541: `product.usedVariants` is what the «Варіант» column tells its label apart from, loaded here
            // for the whole page - the column itself must not ask per row.
            ->modifyQueryUsing(fn ($query) => $query->with(['product.translations', 'product.usedVariants.translations', 'variant.translations', 'currentLocation'])->withExists([
                'occupancies as is_out' => fn ($q) => $q->where('cause', 'booking')->whereNotNull('actual_from')->whereNull('actual_to'),
            ]))
            ->groups([static::modelGroup()])
            ->defaultGroup('catalogue_product_id')
            ->groupingSettingsHidden()
            ->defaultSort('id')
            ->columns([
                TextColumn::make('inventory_no')
                    ->label(fn () => __('Інв. номер'))
                    ->searchable(),
                TextColumn::make('variant_label')
                    ->label(fn () => __('Варіант'))
                    ->state(fn (FleetUnit $record): ?string => static::variantLabelOf($record))
                    ->placeholder(__('не названо'))
                    ->toggleable(),
                TextColumn::make('currentLocation.name')
                    ->toggleable()
                    ->label(fn () => __('Розташування')),
                TextColumn::make('status')
                    ->toggleable()
                    ->label(fn () => __('Статус'))
                    ->formatStateUsing(fn (FleetUnitStatus $state): string => $state->label())
                    ->badge(),
                TextColumn::make('is_out')
                    ->toggleable()
                    ->label(fn () => __('На руках'))
                    ->formatStateUsing(fn ($state): string => $state ? __('так, ще не оглянута') : __('ні')),
                TextColumn::make('acquired_at')
                    ->toggleable()
                    ->label(fn () => __('Придбано'))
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
