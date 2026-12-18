<?php

namespace App\Modules\Rental\Filament\Resources\CatalogueProducts;

use App\Filament\Resources\SentenceCaseResource;
use App\Modules\Rental\Catalogue\AttributesBlockPresenter;
use App\Modules\Rental\Catalogue\CatalogueJournal;
use App\Modules\Rental\Catalogue\ProductCloner;
use App\Modules\Rental\Catalogue\RentalChoiceSource;
use App\Modules\Rental\Catalogue\TariffCopySource;
use App\Modules\Rental\Catalogue\VariantLanguageGap;
use App\Modules\Rental\Catalogue\VariantPriceImpact;
use App\Modules\Rental\Catalogue\VariantsBlockPresenter;
use App\Modules\Rental\Deletion\DeletionGuard;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\WeekendMode;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\CreateCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\ListCatalogueProducts;
use App\Modules\Rental\Filament\Support\ProductPriceColumn;
use App\Modules\Rental\Filament\Support\ProductReadinessColumn;
use App\Modules\Rental\Filament\Support\TranslationPresenceColumns;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueEvent;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\ShopTime;
use App\Support\LanguageNames;
use App\Support\LocalizedName;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

class CatalogueProductResource extends SentenceCaseResource
{
    protected static ?string $model = CatalogueProduct::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Товари');
    }

    public static function getModelLabel(): string
    {
        return __('товар');
    }

    public static function getPluralModelLabel(): string
    {
        return __('товари');
    }

    /**
     * The upper bound on how many day-price fields the "Сходинки тарифу"
     * section renders, regardless of `tier_count`. A guard against a typo
     * freezing the form with thousands of inputs — not a limit from the
     * schema document, which explicitly keeps `rental_tariff_tiers` open
     * beyond 14 days (see the port report).
     */
    private const MAX_RENDERED_TIERS = 60;

    /** P-665: колонки сітки сходинок тарифу за шириною (щільно: 7 у ряд на широкому екрані). */
    public const TIER_GRID_COLUMNS = [
        'default' => 3,
        'sm' => 5,
        'lg' => 7,
    ];

    /**
     * No pricing or availability logic here (card boundary: that lives in
     * App\Modules\Rental\Pricing and is not exercised by this screen).
     * `deposit_amount`, `min_rental_days` and `tariff.weekend_mode` are left
     * without a chosen option by default rather than defaulted to a value,
     * so an untouched field saves as `NULL` ("inherit"), per ADR 0014.
     */

    /**
     * P-664: «Скопіювати тариф з товару…» - вибір товару-джерела з материнської категорії поточного товару та її
     * прямих підкатегорій (лише з тарифом, без самого товару) і ЗАПОВНЕННЯ полів форми; у БД дія не пише,
     * зберігає звичайне «Зберегти».
     */
    private static function copyTariffAction(): Action
    {
        $categoryOf = fn ($livewire, ?CatalogueProduct $record): ?int => filled($livewire->data['catalogue_category_id'] ?? null)
            ? (int) $livewire->data['catalogue_category_id']
            : $record?->catalogue_category_id;

        return Action::make('copyTariff')
            ->label(fn () => __('Скопіювати тариф з товару…'))
            ->icon(Heroicon::OutlinedClipboardDocument)
            ->color('gray')
            ->size('sm')
            ->modalHeading(__('Скопіювати тариф з товару'))
            ->modalDescription(__('Лише товари з тією самою материнською категорією та її підкатегоріями, що мають тариф. Значення тільки заповнять форму - потім натисніть «Зберегти».'))
            ->modalSubmitActionLabel(__('Заповнити форму'))
            ->schema(fn ($livewire, ?CatalogueProduct $record) => [
                Select::make('source_id')
                    ->label(fn () => __('Товар'))
                    ->options(TariffCopySource::options($categoryOf($livewire, $record), $record?->id))
                    ->searchable()
                    ->native(false)
                    ->required()
                    ->placeholder(__('Оберіть товар із тарифом')),
            ])
            ->action(function (array $data, Set $set, $livewire, ?CatalogueProduct $record) use ($categoryOf): void {
                $categoryId = $categoryOf($livewire, $record);
                $sourceId = (int) $data['source_id'];

                $source = TariffCopySource::isAllowed($sourceId, $categoryId, $record?->id)
                    ? CatalogueProduct::find($sourceId)
                    : null;
                $state = $source ? TariffCopySource::formState($source) : null;

                if ($state === null) {
                    Notification::make()->title(__('Не вдалося взяти тариф цього товару'))->danger()->send();

                    return;
                }

                $set('tariff.currency', $state['tariff']['currency']);
                $set('tariff.price_next', $state['tariff']['price_next']);
                $set('tariff.tier_count', $state['tariff']['tier_count']);
                $set('tariff.weekend_mode', $state['tariff']['weekend_mode']);
                $set('tariff_tiers', $state['tariff_tiers']);

                Notification::make()->title(__('Тариф підставлено у форму - натисніть «Зберегти»'))->success()->send();
            });
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                // P-639 (the owner, 08.11): «Основне» is 1261 px on 1600 - taller than the window - so it
                // folds, and what is under it can be reached without scrolling past the whole of it.
                Section::make(__('Основне'))
                    ->collapsible()
                    ->schema([
                        TextInput::make('slug')
                            ->label('Slug')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        TextInput::make('short_name')
                            ->label(fn () => __('Коротка назва для дошки'))
                            ->helperText(__('Як модель називає менеджер: «Alfa 2+1», «Bravo 2 Alu». Одна для всіх мов. Видно лише в заголовку стовпця дошки зайнятості; порожньо — дошка показує повну назву каталогу. Нічим не заповнюється автоматично.'))
                            ->maxLength(64)
                            ->dehydrateStateUsing(fn (?string $state): ?string => ($state = trim((string) $state)) === '' ? null : $state),
                        TextInput::make('article')
                            ->label(fn () => __('Артикул'))
                            ->helperText(__('Похідне: артикул головного варіанта (як у легасі; без головного — першого за порядком). Він може бути не з того варіанта, що ціна. Змінюється на варіанті, не тут.'))
                            ->disabled()
                            ->dehydrated(false),
                        // P-687: the supplier's own words, for whoever writes ours. Read-only and never saved back
                        // from the form; the storefront does not read this column.
                        Textarea::make('supplier_description')
                            ->label(fn () => __('Опис постачальника (довідка)'))
                            ->helperText(__('Це слово постачальника. Воно не публікується й на сайті не показується — з нього пишуть власний опис.'))
                            ->rows(8)
                            ->disabled()
                            ->dehydrated(false)
                            ->visible(fn (?CatalogueProduct $record): bool => filled($record?->supplier_description)),
                        Toggle::make('is_rentable')
                            ->label(fn () => __('Здається в прокат'))
                            ->default(true),
                        Toggle::make('is_published')
                            ->label(fn () => __('Опублікований на сайті'))
                            ->default(false),
                        // P-679 (the owner, 17.12): the canonical category and the extra ones are read
                        // as one thing, so they stand one under the other - a one-column grid inside
                        // the section's two. Giving each of them `columnSpanFull()` stacks them too,
                        // but it leaves `is_published` alone in its row with an empty cell beside it,
                        // and the card asked for no such holes. Nothing else in the section moved.
                        Grid::make(1)
                            ->columnSpan(1)
                            ->schema([
                                Select::make('catalogue_category_id')
                                    ->label(fn () => __('Категорія'))
                                    ->helperText(__('Може бути порожньою — у легасі так само є товари без категорії'))
                                    ->options(
                                        fn () => CatalogueCategory::query()
                                            ->with('translations')
                                            ->get()
                                            ->mapWithKeys(fn (CatalogueCategory $category) => [
                                                $category->id => CatalogueCategoryResource::categoryLabel($category),
                                            ])
                                    )
                                    ->searchable()
                                    ->native(false),
                                // P-668: the OTHER categories the product is shown in - the pivot
                                // (`catalogue_category_product`), not the canonical column above. Written
                                // through `CategoryMembership`, never `sync()`: see
                                // `SyncsExtraCategories` and the helper's own docblock.
                                Select::make('categories')
                                    ->label(fn () => __('Додаткові категорії'))
                                    ->helperText(__('Де товар показується, крім власної категорії. Категорія з поля «Категорія» лишається тут завжди — зняти її можна, лише змінивши саму категорію (ADR 0016).'))
                                    ->multiple()
                                    ->options(
                                        fn () => CatalogueCategory::query()
                                            ->with('translations')
                                            ->orderBy('sort')
                                            ->orderBy('id')
                                            ->get()
                                            ->mapWithKeys(fn (CatalogueCategory $category) => [
                                                $category->id => CatalogueCategoryResource::categoryLabel($category),
                                            ])
                                    )
                                    ->searchable()
                                    ->native(false)
                                    // Not a column and not a relationship field: Filament's own relationship
                                    // saving goes through `sync()`, which deletes every pivot row of the product
                                    // - the canonical one included - with no `saving` event to catch it. Left
                                    // undehydrated, the field reaches neither the row nor the journal's column
                                    // set, and the pages read its state and write through `CategoryMembership`.
                                    ->dehydrated(false),
                            ]),
                        TextInput::make('min_rental_days')
                            ->label(fn () => __('Мін. днів оренди (перевизначення)'))
                            ->helperText(__('Порожньо — діє загальне налаштування'))
                            ->numeric()
                            ->minValue(1),
                        Toggle::make('tracks_units')
                            ->label(fn () => __('Стежимо за кожною річчю окремо'))
                            ->helperText(__('Увімкнено: кожна річ — одиниця в парку, і кількість рахується з них. Вимкнено: кількість вводите тут, одиниць немає. Змінити режим, коли вже щось введено, система не дає: спершу прибріть введене.'))
                            ->default(false)
                            ->live()
                            ->rules([
                                fn (?CatalogueProduct $record, Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($record, $get): void {
                                    if ($record === null) {
                                        return;
                                    }
                                    // P-120: the capacity is read from the form, not the record. Clearing
                                    // the field is what lets the switch through; `0` is an entered number
                                    // and still blocks, only empty means "unknown" (P-107). Only a switch
                                    // is policed: on an already tracked model the field is disabled and
                                    // whatever it carries is dropped on save.
                                    $entered = $get('fleet_capacity');
                                    if ($value && ! $record->tracks_units && $entered !== null && $entered !== '') {
                                        $fail(__('Спершу очистіть введену місткість: у режимі «стежимо» кількість береться з одиниць.'));
                                    }
                                    if (! $value && $record->tracks_units && $record->fleetUnits()->exists()) {
                                        $fail(__('У моделі є заведені одиниці: з режиму «стежимо» перемкнути не можна.'));
                                    }
                                },
                            ]),
                        TextInput::make('fleet_capacity')
                            ->label(fn () => __('Скільки є, од.'))
                            ->helperText(__('Лише коли за кожною річчю не стежимо. Порожньо означає «невідомо», а не нуль.'))
                            ->placeholder(function (Get $get, ?CatalogueProduct $record): string {
                                if (! $get('tracks_units')) {
                                    return __('невідомо');
                                }
                                // P-120: mode and number from one source. Units can only exist on a
                                // model saved as tracked; before the switch is saved there are none,
                                // whatever capacity is stored (that number is not derived from units).
                                $units = $record?->tracks_units ? $record->capacity() : null;

                                return $units === null ? __('рахується з одиниць: їх ще не заведено, невідомо') : __('рахується з одиниць: :units', ['units' => $units]);
                            })
                            ->numeric()
                            ->minValue(0)
                            ->disabled(fn (Get $get): bool => (bool) $get('tracks_units'))
                            // P-120: always saved, as NULL while tracking — otherwise a cleared
                            // field would never reach the database and the stored number would
                            // linger unseen, breaking "exactly one of the two is filled" (P-107).
                            ->dehydrated()
                            ->dehydrateStateUsing(fn (Get $get, mixed $state): mixed => $get('tracks_units') || $state === '' ? null : $state),
                        TextInput::make('servicing_days')
                            ->label(fn () => __('Днів на обслуговування'))
                            ->required()
                            ->numeric()
                            ->minValue(0),
                        TextInput::make('price')
                            ->label(fn () => __('Ціна на сайті, грн'))
                            ->helperText(__('Похідне (ADR 0023): ціна б/в-варіанта; немає б/в — перший новий за сортуванням. Немає жодного варіанта — порожньо, не 0'))
                            ->placeholder(__('— немає жодного варіанта, ціни немає —'))
                            ->disabled()
                            ->dehydrated(false),
                        TextInput::make('deposit_amount')
                            ->label(fn () => __('Застава, грн'))
                            ->helperText(__('Порожньо = порахувати з ціни б/в, а без неї — з ціни нового; 0 = застави немає (ADR 0014). Це різні речі'))
                            ->numeric()
                            ->minValue(0),
                        TextInput::make('legacy_id')
                            ->label(fn () => __('ID у легасі'))
                            ->numeric()
                            ->disabled()
                            ->dehydrated(false),
                    ])
                    ->columns(2),

                // P-674 (ADR 0041): one tab per language of `config('locales.content')`, in its order.
                // Two of them were written out here, and a third would have had to be written out too.
                Tabs::make(__('Переклади'))
                    ->tabs(array_values(array_map(
                        fn (string $locale, string $endonym) => Tab::make($locale)
                            ->label($endonym)
                            // The badge says «немає» for a language this record has no row in - the
                            // normal state of a new language, not a fault (ADR 0009: a missing
                            // translation is never invented from another).
                            ->badge(fn (?CatalogueProduct $record) => ($record && ! $record->translations->firstWhere('locale', $locale)) ? __('немає') : null)
                            ->badgeColor('warning')
                            ->schema(static::translationFieldset($locale)),
                        array_keys(LanguageNames::content()),
                        array_values(LanguageNames::content()),
                    ))),

                Section::make(__('Тариф'))
                    ->schema([
                        Actions::make([static::copyTariffAction()])
                            ->key('tariff-copy')
                            ->columnSpan(2),
                        TextInput::make('tariff.currency')
                            ->label(fn () => __('Валюта'))
                            ->required()
                            ->default('UAH')
                            ->maxLength(3),
                        TextInput::make('tariff.price_next')
                            ->label(fn () => __('Ціна за кожен наступний день'))
                            ->required()
                            ->numeric()
                            ->minValue(0)
                            ->default(0),
                        TextInput::make('tariff.tier_count')
                            ->label(fn () => __('Довжина сходів (днів)'))
                            ->helperText(__('Після цього дня застосовується "ціна за кожен наступний день"'))
                            ->required()
                            ->numeric()
                            ->minValue(0)
                            ->default(14)
                            ->live(),
                        Select::make('tariff.weekend_mode')
                            ->label(fn () => __('Акція вихідних'))
                            ->helperText(__('Порожньо = успадкувати із загальних налаштувань'))
                            ->options([
                                WeekendMode::Enabled->value => __('Увімкнена для цього товару'),
                                WeekendMode::Disabled->value => __('Вимкнена для цього товару'),
                            ]),
                    ])
                    ->columns(2),

                Section::make(__('Сходинки тарифу'))
                    ->description(__('Порожнє поле означає, що сходинки на цей день немає, а не нульову ціну.'))
                    ->schema(
                        fn (Get $get) => collect(range(
                            1,
                            min((int) ($get('tariff.tier_count') ?? 0), self::MAX_RENDERED_TIERS)
                        ))->map(
                            fn (int $day) => TextInput::make("tariff_tiers.{$day}")
                                ->label(fn () => __('День :day', ['day' => $day]))
                                ->numeric()
                                ->minValue(0)
                        )->all()
                    )
                    // P-665: щільна сітка - 14 днів лягають у 2 ряди по 7 (було 4 колонки = 4 високі ряди).
                    ->columns(self::TIER_GRID_COLUMNS)
                    ->compact(),

                // P-20 (docs/tasks/P-20-variants-block-layout.md), P-16's
                // model ("файл належить товару, варіант обирає підмножину"):
                // the product's gallery shown once, read-only, same reasons
                // as "Варіанти" below — hidden on the create page (no record
                // yet), always rendered on edit including for zero images.
                //
                // P-22 (docs/tasks/P-22-gallery-full-width.md): full width,
                // same as "Варіанти" — the section used to share a row with
                // "Варіанти" and be squeezed into half the page, empty space
                // beside it, while its own thumbnail cap
                // (`VariantsBlockPresenter::GALLERY_THUMBNAIL_LIMIT`) still
                // hid photos that would have fit.
                //
                // P-25 (docs/tasks/P-25-gallery-all-thumbs.md): that cap is
                // gone — thumbnails wrap onto a second row instead of hiding
                // behind "ще N", so `GALLERY_THUMBNAIL_LIMIT` no longer
                // exists at all (the variant row's own, narrower, cap is
                // unaffected).
                Section::make(__('Зображення'))
                    ->description(__('Галерея товару. Варіант із власним набором — лише його підмножина, у таблиці варіантів нижче.'))
                    ->visible(fn (?CatalogueProduct $record): bool => $record !== null)
                    ->columnSpanFull()
                    ->schema([
                        View::make('filament.rental.catalogue.gallery')
                            ->viewData(fn (?CatalogueProduct $record): array => [
                                'product' => $record,
                                'images' => $record?->images ?? collect(),
                            ]),
                    ]),

                // P-18 (docs/tasks/P-18-variants-block.md), ADR 0021: the
                // variants table, one row per variant. P-64
                // (docs/tasks/P-64-create-variant.md) added create/edit/delete
                // for the variants a person made — those without `legacy_id`;
                // imported ones stay read-only, because the next
                // `rental:catalogue:variants:import` would overwrite a hand edit
                // (`ManagesProductVariants`). The buttons are not form fields:
                // nothing here is dehydrated, the product form's own Save
                // never writes a variant. Hidden on the create page (no record,
                // therefore nowhere to attach a variant yet — the block's
                // sibling note on that page says so); on the edit page it
                // always renders, including for a product with zero variants.
                Section::make(__('Ціна й артикул'))
                    ->description(__('Ціна й артикул товару на сайті не вводяться тут: вони беруться з варіантів (ADR 0023). Спершу збережіть товар — після цього в картці зʼявиться блок «Варіанти», і там додається перший варіант. Без нього у товару не буде ні ціни, ні артикула.'))
                    ->visible(fn (?CatalogueProduct $record): bool => $record === null)
                    // Full width on the create page only: Filament still emits
                    // a hidden section's grid wrapper, and an unconditional
                    // `columnSpanFull()` would add a third full-width wrapper
                    // to the edit page.
                    ->columnSpan(fn (?CatalogueProduct $record) => $record === null ? 'full' : 1)
                    ->schema([]),

                Section::make(__('Варіанти'))
                    ->description(__('Створені тут варіанти (позначені «створено вручну») можна змінювати й видаляти. Перенесені з легасі приходять з ETL і stocksync, їх тут лише видно: наступний імпорт переписав би правку.'))
                    ->visible(fn (?CatalogueProduct $record): bool => $record !== null)
                    // P-20, second round: seven columns and up to eighteen
                    // rows do not fit half a page, whatever the gallery
                    // above does — this section takes the full width of
                    // whatever grid it is placed in, explicitly.
                    ->columnSpanFull()
                    ->schema([
                        // P-518: where the renter's list of sizes comes from - the park or the catalogue grid.
                        View::make('filament.rental.catalogue.choice-source')
                            ->viewData(fn (?CatalogueProduct $record): array => [
                                'sentence' => $record !== null ? RentalChoiceSource::sentence($record) : '',
                            ]),
                        // P-547: which used rows have no Ukrainian name - counted from the data, never written down.
                        View::make('filament.rental.catalogue.language-gap')
                            ->viewData(fn (?CatalogueProduct $record): array => [
                                'sentence' => $record !== null ? VariantLanguageGap::productSentence($record) : '',
                            ]),
                        View::make('filament.rental.catalogue.variants')
                            ->viewData(fn (?CatalogueProduct $record): array => [
                                'groups' => $record !== null ? VariantsBlockPresenter::groups($record) : null,
                                'priceNote' => $record !== null ? VariantPriceImpact::currentSentence($record) : null,
                            ]),
                    ]),

                // P-300 (docs/tasks/P-300-two-thousand-values-that-nobody-can-see.md),
                // ADR 0022/0029: the product's type and characteristics, shown
                // only. A `View`, not a field: nothing is dehydrated, so the
                // product's Save cannot write a row of `catalogue_attribute_values`.
                Section::make(__('Характеристики'))
                    ->description(__('Тип товару й значення характеристик, перенесені з легасі. Тут їх лише видно: наступний імпорт переписав би правку (ADR 0029).'))
                    ->visible(fn (?CatalogueProduct $record): bool => $record !== null)
                    // Full width on the two-column form, but not via `columnSpanFull()`:
                    // `CatalogueProductVariantsBlockTest` pins the number of
                    // `1 / -1` spans on this page at two (gallery and variants).
                    ->columnSpan(['lg' => 2])
                    ->schema([
                        View::make('filament.rental.catalogue.product-attributes')
                            ->viewData(fn (?CatalogueProduct $record): array => [
                                'block' => $record !== null ? AttributesBlockPresenter::build($record) : null,
                            ]),
                    ]),
            ]);
    }

    /**
     * @return array<int, Component>
     */
    protected static function translationFieldset(string $locale): array
    {
        return [
            TextInput::make("translations.{$locale}.name")
                ->label(fn () => __('Назва'))
                ->rule("required_with:data.translations.{$locale}.summary,data.translations.{$locale}.description,data.translations.{$locale}.kit,data.translations.{$locale}.extra_info,data.translations.{$locale}.seo_title,data.translations.{$locale}.seo_description")
                ->maxLength(255),
            Textarea::make("translations.{$locale}.summary")
                ->label(fn () => __('Анонс')),
            Textarea::make("translations.{$locale}.description")
                ->label(fn () => __('Опис')),
            // P-655 (the owner, 04.12): what the thing COMES WITH, in its own field and its own language,
            // because until now it was typed into «Опис» beside real prose and the page had no way to tell
            // the two apart. Empty is the normal state - the storefront then shows no «Комплектація» tab at
            // all - and nothing fills it automatically: the owner curates it product by product.
            Textarea::make("translations.{$locale}.kit")
                ->label(fn () => __('Комплектація'))
                ->helperText(__('Що видається разом із річчю: «2 дуги у чохлі, 18 кілочків, верхній тент…». Порожньо — вкладки на сайті немає.')),
            Textarea::make("translations.{$locale}.extra_info")
                ->label(fn () => __('Прокатна довідка'))
                ->helperText(__('Характеристики й умови видачі, як їх тримає легасі. Переписується імпортом.')),
            TextInput::make("translations.{$locale}.seo_title")
                ->label(fn () => __('SEO-заголовок'))
                ->maxLength(255),
            Textarea::make("translations.{$locale}.seo_description")
                ->label(fn () => __('SEO-опис')),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            // `variants` is eager-loaded here, not lazy per row: `price`
            // and `article` are accessors derived from it
            // (P-15, rule updated by P-36/ADR 0023) — without this,
            // rendering the list would issue one extra query per row
            // instead of one for the whole page.
            ->modifyQueryUsing(fn (Builder $query) => $query
                // P-579 put `variants.translations` here, where `variants` already was: the «Без назви» column reads the
                // row's own variants, so the list keeps costing the same number of queries whatever its length.
                ->with(['translations', 'category.translations', 'variants.translations', 'tariff', 'fleetUnits.variant.translations'])
                // P-539: the number of units is asked of the park in the query (one subselect for the page), never counted in the view.
                ->withCount(['fleetUnits as live_units_count' => fn (Builder $q) => $q->where('status', '!=', FleetUnitStatus::WrittenOff->value)]))
            // P-114: an unpublished product is a pale row. Read off the
            // record, not off the "Опублікований" column (which is
            // toggleable), and off `is_published` alone: `is_rentable` is a
            // different axis (ADR 0024) and must not look the same.
            ->recordClasses(fn (CatalogueProduct $record): ?string => $record->is_published ? null : 'adm-row-dimmed')
            ->columns([
                TextColumn::make('name')
                    ->label(fn () => __('Назва'))
                    ->state(fn (CatalogueProduct $record) => LocalizedName::of($record->translations))
                    ->searchable(
                        query: fn (Builder $query, string $search) => $query->whereHas(
                            'translations',
                            fn (Builder $q) => $q->where('name', 'like', "%{$search}%")
                        ),
                    ),
                TextColumn::make('live_units_count')
                    ->label(fn () => __('Одиниць'))
                    ->numeric()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('choice_source')
                    ->label(fn () => __('Перелік з'))
                    ->state(fn (CatalogueProduct $record): string => RentalChoiceSource::listWord($record, (int) $record->live_units_count))
                    ->formatStateUsing(fn (string $state): string => __($state))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Парк' => 'success',
                        'Варіант не названо' => 'warning',
                        default => 'gray',
                    })
                    ->toggleable(),
                // P-579: the variants with NOTHING typed for a name, in any language. Harmless on the storefront
                // (they offer themselves nowhere, P-556) and therefore invisible - so they are named HERE, where a
                // person comes to name them. The description says WHICH, by id and state, never a count alone.
                // The owner's narrowing of 01.11: only the truly blank ones, not the 153 whose name is their state
                // alone - those are the lighter illness and would drown this list ({@see VariantLanguageGap::isBlank}).
                TextColumn::make('nameless_variants')
                    ->label(fn () => __('Без назви'))
                    ->state(fn (CatalogueProduct $record): int => VariantLanguageGap::blankCount($record))
                    ->description(fn (CatalogueProduct $record): string => VariantLanguageGap::blankNote($record))
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'warning' : 'gray')
                    ->toggleable(),
                TextColumn::make('slug')
                    ->label('Slug')
                    ->searchable()
                    ->toggleable(),
                IconColumn::make('is_rentable')
                    ->label(fn () => __('Прокат'))
                    ->boolean()
                    ->toggleable(),
                IconColumn::make('is_published')
                    ->label(fn () => __('Опублікований'))
                    ->boolean()
                    ->toggleable(),
                TextColumn::make('category.id')
                    ->label(fn () => __('Категорія'))
                    ->state(fn (CatalogueProduct $record) => $record->category ? CatalogueCategoryResource::categoryLabel($record->category) : null)
                    ->placeholder(__('— без категорії —'))
                    ->toggleable(),
                // P-675: a tick per language of `config('locales.content')`; de and en come hidden.
                ...TranslationPresenceColumns::make(),
                ProductPriceColumn::make(),
                ProductReadinessColumn::make(),
                TextColumn::make('article')
                    ->label(fn () => __('Артикул'))
                    // P-76: `article` is the main variant's (main_variant_id,
                    // else first by sort/id), not a column — searches that
                    // same variant. Deliberately not the variant the price
                    // column reads (ADR 0023): the two differ on purpose.
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereExists(
                        fn ($q) => $q->selectRaw('1')
                            ->from('catalogue_product_variants as mv')
                            ->whereColumn('mv.catalogue_product_id', 'catalogue_products.id')
                            ->where('mv.article', 'like', "%{$search}%")
                            ->whereRaw(
                                'mv.id = coalesce((select lv.id from catalogue_product_variants as lv'
                                .' where lv.id = catalogue_products.main_variant_id'
                                .' and lv.catalogue_product_id = catalogue_products.id),'
                                .' (select fv.id from catalogue_product_variants as fv'
                                .' where fv.catalogue_product_id = catalogue_products.id'
                                .' order by fv.sort, fv.id limit 1))'
                            )
                    ))
                    ->toggleable(),
                TextColumn::make('legacy_id')
                    ->label(fn () => __('ID у легасі'))
                    ->numeric()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label(fn () => __('Створено'))
                    ->dateTime()->timezone(ShopTime::zone())
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label(fn () => __('Оновлено'))
                    ->dateTime()->timezone(ShopTime::zone())
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                ProductReadinessColumn::filter(),
                Filter::make('no_units')
                    ->label(fn () => __('Парку немає: жодної одиниці'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereDoesntHave(
                        'fleetUnits',
                        fn (Builder $q) => $q->where('status', '!=', FleetUnitStatus::WrittenOff->value),
                    )),
                // P-579: the predicate lives in PHP (the label is composed there, state fragment and all), so the
                // filter materialises it instead of guessing at it in SQL - one query for the catalogue, then ids.
                Filter::make('nameless_variants')
                    ->label(fn () => __('Є варіанти без назви (жодною мовою)'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereIn('id', VariantLanguageGap::productsWithBlank())),
                TernaryFilter::make('is_rentable')
                    ->label(fn () => __('Здається в прокат')),
                TernaryFilter::make('is_published')
                    ->label(fn () => __('Опублікований')),
                SelectFilter::make('catalogue_category_id')
                    ->label(fn () => __('Категорія'))
                    ->options(
                        fn () => CatalogueCategory::query()
                            ->with('translations')
                            ->get()
                            ->mapWithKeys(fn (CatalogueCategory $category) => [
                                $category->id => CatalogueCategoryResource::categoryLabel($category),
                            ])
                    ),
                // Not decoration: this is the screen that shows what is left
                // to translate (card task item 4).
                TernaryFilter::make('has_uk_translation')
                    ->label(fn () => __('Українська версія'))
                    ->placeholder(__('Будь-які'))
                    ->trueLabel(__('Є українська версія'))
                    ->falseLabel(__('Немає української версії'))
                    ->queries(
                        true: fn (Builder $query) => $query->whereHas('translations', fn (Builder $q) => $q->where('locale', 'uk')),
                        false: fn (Builder $query) => $query->whereDoesntHave('translations', fn (Builder $q) => $q->where('locale', 'uk')),
                    ),
                // P-675: the same question for any language, and the one above stays because the
                // Ukrainian version is asked about daily while German is asked about per batch of
                // work. Only the lack is filterable here: «which are still missing en» is the
                // question somebody dividing up P-678 asks, and «which already have en» is not.
                SelectFilter::make('missing_translation')
                    ->label(fn () => __('Немає перекладу мовою'))
                    ->options(fn () => LanguageNames::content())
                    ->query(fn (Builder $query, array $data) => blank($data['value'] ?? null)
                        ? $query
                        : $query->whereDoesntHave('translations', fn (Builder $q) => $q->where('locale', $data['value']))),
            ])
            ->recordActions([
                EditAction::make(),
                static::cloneAction(),
                // P-279: the journal of this product, in a window; the words are the labels of the form.
                Action::make('journal')->label(fn () => __('Журнал'))->icon(Heroicon::OutlinedClipboardDocumentList)->color('gray')
                    ->modalHeading(fn (CatalogueProduct $record) => __('Журнал товару «:name»', ['name' => CatalogueJournal::productTitle($record)]))
                    ->modalContent(fn (CatalogueProduct $record) => view('filament.rental.catalogue.journal', ['journal' => CatalogueJournal::about(CatalogueEvent::PRODUCT, $record->id)]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Закрити')),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    static::deleteBulkAction(),
                ]),
            ]);
    }

    /**
     * P-662: a deep copy as a draft, straight into its edit screen; the copying
     * itself lives in {@see ProductCloner}, this is only the button.
     *
     * P-666 moved it out of `table()` so that the row of «Каталог прокату»
     * (`Pages\RentalCatalogue::table()`, which calls this method) shows the SAME
     * action instead of a second spelling of it — the owner looked for the clone
     * there first, since that screen is where the catalogue is browsed. One
     * definition, two tables: a copy would drift in the label, the notification
     * or the redirect, and nothing would redden.
     */
    public static function cloneAction(): Action
    {
        return Action::make('clone')->label(fn () => __('Клонувати'))->icon(Heroicon::OutlinedDocumentDuplicate)->color('gray')
            ->action(function (CatalogueProduct $record) {
                $copy = app(ProductCloner::class)->clone($record);

                Notification::make()->title(__('Створено чернетку на базі товару'))->success()->send();

                return redirect(static::getUrl('edit', ['record' => $copy]));
            });
    }

    /**
     * docs/tasks/P-24-delete-guards.md's rule for mass actions (from
     * P-09): reports how many were deleted and how many skipped, and why —
     * a product held by `fleet_units`/`occupancies`/`rental_bookings` is
     * skipped instead of producing a 500 for the whole batch.
     */
    protected static function deleteBulkAction(): DeleteBulkAction
    {
        return DeleteBulkAction::make()
            ->action(function (EloquentCollection $records): void {
                $titles = $records->mapWithKeys(fn (CatalogueProduct $product) => [$product->id => CatalogueJournal::productTitle($product)]);
                $result = DeletionGuard::deleteMany(
                    $records,
                    fn (CatalogueProduct $product) => DeletionGuard::forProduct($product),
                );
                // P-279: a line for each product that really went (a blocked one is still there).
                foreach ($records->reject(fn (CatalogueProduct $product) => $product->exists) as $gone) {
                    CatalogueJournal::deleted(auth()->user(), CatalogueEvent::PRODUCT, $gone->id, $titles[$gone->id]);
                }

                Notification::make()
                    ->title(__('Видалення товарів'))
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
            'index' => ListCatalogueProducts::route('/'),
            'create' => CreateCatalogueProduct::route('/create'),
            'edit' => EditCatalogueProduct::route('/{record}/edit'),
        ];
    }
}
