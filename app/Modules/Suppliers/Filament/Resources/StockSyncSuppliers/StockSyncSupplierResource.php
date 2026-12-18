<?php

namespace App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers;

use App\Access\PowerLayout;
use App\Filament\Resources\SentenceCaseResource;
use App\Modules\Suppliers\Enums\StockSyncAuth;
use App\Modules\Suppliers\Enums\StockSyncQuantity;
use App\Modules\Suppliers\Filament\Components\NativeMultiSelect;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\CreateStockSyncSupplier;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\EditStockSyncSupplier;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\ListStockSyncRuns;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\ListStockSyncSuppliers;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\ViewStockSyncRun;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\Profile\CatalogueBrands;
use App\Modules\Suppliers\Profile\ColorDictionary;
use App\Modules\Suppliers\Profile\SupplierAttributeMap;
use App\Modules\Suppliers\Profile\SupplierProfileForm;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * docs/tasks/P-516 + P-520: the supplier profile, the whole form of the legacy plugin's "Постачальники" tab.
 *
 * P-516 built a screen of six controls (the entrance only); the owner showed the legacy's form - nine blocks - and
 * said to carry THAT over and invent nothing, so P-520 replaced it. Labels, hints and option texts are the legacy's
 * own (`js/stocksync.js`), pinned by `SupplierProfileFormTextTest` against a fixture checked against the legacy
 * files. What the form reads and writes is {@see SupplierProfileForm} (the legacy's `defaults()` / `sanitize()`).
 *
 * THE PASSWORD IS WRITE-ONLY, still (P-516). `$hidden` on the model keeps it out of toArray(), but a form reads
 * attributes directly, so an ordinary field would put the decrypted password into the page. The field is named
 * `new_password` - not a column - so nothing can fill it from the record, and the pages map it onto the column only
 * when something was typed. `auth_extra` is no longer secret AS A WHOLE (P-520): its three keys that the legacy
 * shows as ordinary fields (`login_field`, `password_field`, `link_pattern` - names of fields of someone else's
 * public login page) are in the form; every other key is neither shown nor overwritten.
 */
class StockSyncSupplierResource extends SentenceCaseResource
{
    protected static ?string $model = StockSyncSupplier::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Постачальники');
    }

    // P-153: a setup screen leaves the main menu for the one group - the main menu is the daily work, and
    // SetupMenuGroupTest pins both lists. 903 puts it after the Nova Poshta directory (902), at the end.
    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('Наладка');
    }

    protected static ?int $navigationSort = 903;

    public static function getModelLabel(): string
    {
        return __('постачальника');
    }

    public static function getPluralModelLabel(): string
    {
        return __('постачальники');
    }

    /**
     * P-248 / ADR 0031: a screen is neither allowed nor forbidden by default - it lives under exactly one
     * power, and the guard of completeness only sees screens that say so with a `canAccess` of their own.
     * This one holds the entrance to a third party's site, so it goes where its menu group already is:
     * `Power::Setup`, beside the board marks and the Nova Poshta directory. P-516 named the choice for the
     * owner; `PowerLayout::fullAccessOnly()` is the other place it could live.
     */
    public static function canAccess(): bool
    {
        return PowerLayout::opens(auth()->user(), self::class);
    }

    public static function canCreate(): bool
    {
        return true;
    }

    /**
     * "є" when a password is stored: the screen says that and never more. NOT about the viewer's access to this
     * screen - who may open it is `canAccess()`.
     */
    public static function hasCredentials(StockSyncSupplier $supplier): bool
    {
        return (string) $supplier->auth_password !== '';
    }

    /** "Склад" is the one control of the legacy form with no column behind it - see {@see self::form()}. */
    public const STOCK_OPTIONS = [0 => 'Загальний залишок SKU'];

    public static function form(Schema $schema): Schema
    {
        $isUrl = fn (Get $get): bool => $get('source_type') === 'url';
        $hasEntrance = fn (Get $get): bool => $get('source_type') === 'url' && $get('auth_type') !== 'none';
        $isForm = fn (Get $get): bool => $get('source_type') === 'url' && $get('auth_type') === 'form';
        $number = fn (TextInput $field): TextInput => $field->numeric()->minValue(0);

        // P-656 (the owner, 04.12): the layout rule of P-639 applied to THIS screen - a heavy block takes the
        // full width, and only short blocks pair up. The form is a two-column grid (Filament's own default for
        // a resource page), and left to itself it put «Джерело файлу залишків» - ten fields when the source is
        // a url behind a login form - beside «Аркуш», which is two numbers: 1461 px against 313, so under
        // «Аркуш» stood 1172 px of nothing. Measured at 1600 px on 04.12, before and after.
        //
        // Every section below therefore says its span out loud. The only pair left is «Профіль» (490) and
        // «Аркуш» (313), which differ by 177 px - a step, not a hole.
        return $schema->components([
            Html::make(fn (?StockSyncSupplier $record): HtmlString => new HtmlString(
                '<strong>'.e($record === null ? __('Новий постачальник') : ($record->name ?: __('Новий постачальник'))).'</strong> <span>'
                .($record === null ? __('новий') : 'id '.$record->id).'</span>'
            ))->columnSpanFull(),

            Section::make(__('Профіль'))->schema([
                TextInput::make('name')->label(fn () => __('Назва'))->maxLength(255),
                TextInput::make('code')->label(fn () => __('Код'))->maxLength(32)
                    ->helperText(__('Латиниця, цифри та підкреслення: tramp, terra_incognita.'))
                    ->rule(fn (?StockSyncSupplier $record) => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        $code = (string) preg_replace('~[^a-z0-9_]~', '', strtolower((string) $value));
                        if ($code === '') {
                            $fail(__('Вкажіть код постачальника латиницею, наприклад tramp.'));
                        } elseif (StockSyncSupplier::where('code', $code)->where('id', '!=', $record?->id ?? 0)->exists()) {
                            $fail(__('Постачальник з кодом «:code» уже існує.', ['code' => $code]));
                        }
                    }),
                Fieldset::make(__('Стан'))->schema([
                    Checkbox::make('is_enabled')->label(fn () => __('Постачальник увімкнений')),
                ]),
                $number(TextInput::make('sort')->label(fn () => __('Порядок'))),
            ]),

            // «Аркуш» stands HERE, next to «Профіль», and not after the source as it used to: the grid fills
            // row by row, so a short block separated from its neighbour by a full-width one is left alone in
            // half a row - measured 04.12, 1389 px of nothing beside «Профіль» when the two were apart.
            Section::make(__('Аркуш'))->schema([
                $number(TextInput::make('sheet_index')->label(fn () => __('Номер аркуша')))->helperText(__('Перший аркуш — 0.')),
                $number(TextInput::make('skip_rows')->label(fn () => __('Пропустити рядків')))->helperText(__('Шапка файлу залишків.')),
            ]),

            // The tallest block of the screen, and the one the owner reads first: full width, and it folds,
            // because P-639's addendum asks a section taller than a window to be foldable. `collapsible()`
            // only gives it the hinge - it opens as it always did.
            Section::make(__('Джерело файлу залишків'))->columnSpanFull()->collapsible()->schema([
                Select::make('source_type')->label(fn () => __('Тип джерела'))->options(SupplierProfileForm::translated(SupplierProfileForm::sourceTypes()))
                    ->live()->required(),
                TextInput::make('source_path')->label(fn () => __('Шлях'))->maxLength(255)
                    ->visible(fn (Get $get): bool => $get('source_type') === 'folder')
                    ->helperText(__('Файл або папка на сервері. З папки береться найсвіжіший .xlsx.')),
                TextInput::make('source_url')->label(fn () => __('Посилання на файл залишків'))->maxLength(255)->visible($isUrl)
                    ->helperText(__('Пряме посилання на .xlsx/.xls/.yml АБО сторінка, де є посилання на файл. Google Sheets — встав звичайне посилання на таблицю (вона має бути «доступна за посиланням»); плагін сам візьме експорт .xlsx.')),
                Select::make('auth_type')->label(fn () => __('Авторизація'))->options(SupplierProfileForm::translated(SupplierProfileForm::authTypes()))
                    ->live()->required()->visible($isUrl),
                TextInput::make('auth_login')->label(fn () => __('Логін'))->maxLength(255)->visible($hasEntrance)
                    ->helperText(__('Можна лишити порожнім, якщо вхід лише за паролем (напр. Terra).')),
                // WRITE-ONLY, as P-516 made it: the name is not a column, so nothing can fill it from the record.
                TextInput::make('new_password')->label(fn () => __('Пароль'))->password()->dehydrated()->visible($hasEntrance)
                    ->autocomplete('new-password')
                    ->placeholder(fn (?StockSyncSupplier $record): string => $record !== null && self::hasCredentials($record) ? __('збережено — лишіть порожнім') : ''),
                Text::make(fn (?StockSyncSupplier $record): string => $record !== null && self::hasCredentials($record) ? __('Пароль збережено') : __('Пароля немає'))
                    ->visible($hasEntrance),
                TextInput::make('auth_url')->label(fn () => __('Адреса форми входу'))->maxLength(255)->visible($isForm)
                    ->helperText(__('Куди слати форму входу. Порожнє — та сама адреса, що «Посилання на файл залишків».')),
                TextInput::make('auth_extra.login_field')->label(fn () => __('Ім’я поля логіна'))->visible($isForm)
                    ->helperText(__('Порожнє — логін не надсилається (вхід лише паролем).')),
                TextInput::make('auth_extra.password_field')->label(fn () => __('Ім’я поля пароля'))->visible($isForm),
                TextInput::make('auth_extra.link_pattern')->label(fn () => __('Шаблон посилання на файл'))
                    ->visible(fn (Get $get): bool => $get('source_type') === 'url' && ($get('auth_type') !== 'none' || filled($get('source_url'))))
                    ->helperText(__('Якщо за посиланням — сторінка: як знайти на ній файл. Порожнє — авто (.xls/.xlsx, перевага «rest»). Можна підрядок (напр. terra-rest) або регекс (~...~).')),
                TextInput::make('media_url')->label(fn () => __('Посилання на XML з фото та описами'))->maxLength(255)->visible($isUrl)
                    ->helperText(__('Окремий XML-фід постачальника з фото та описами варіантів (напр. Gorgany b2b.xml). Використовує ту саму авторизацію, що й файл залишків. Порожнє — оновлення фото вимкнено.')),
                // The legacy's own button inside the section carries the English label "Test connection"; the one
                // at the bottom is "Перевірити джерело". Both run the same probe.
                Group::make([
                    Actions::make([
                        Action::make('probeSourceHere')->label('Test connection')
                            ->action(fn ($livewire) => $livewire->probeSource()),
                    ])->key('probeHere'),
                    Html::make(fn ($livewire): HtmlString => self::probeLine($livewire)),
                    Text::make(__('Завантажує файл за цими налаштуваннями й перевіряє, що він читається (профіль спершу збережеться).')),
                ])->visible(fn (Get $get): bool => in_array($get('source_type'), ['url', 'folder'], true)),
            ]),

            // P-639 (the owner, 08.11): the three tall blocks of this screen - 645, 1018 and 913 px on 1600 -
            // fold, so the profile can be read without scrolling past the whole of its mapping.
            Section::make(__('Колонки'))->collapsible()->columnSpanFull()->schema([
                Select::make('column_map.match_target')->label(fn () => __('Зіставляти з полем каталогу'))
                    ->options(SupplierProfileForm::translated(SupplierProfileForm::matchTargets()))
                    ->helperText(__('З яким полем товару порівнювати ключ із файлу залишків. Для цього магазину — штрихкод сканера.')),
                Select::make('column_map.match')->label(fn () => __('Ключ у файлі залишків'))
                    ->options(SupplierProfileForm::translated(SupplierProfileForm::matchFields()))
                    ->helperText(__('Значення якої колонки файлу залишків є цим ключем.')),
                // A column is typed as a NUMBER or a LETTER; ColumnMap/XlsxFile::normalizeColumn reads both.
                Grid::make(['default' => 3, 'xl' => 9])->schema(array_map(
                    fn (string $field, string $label) => TextInput::make('column_map.'.$field)->label($label)->placeholder(__('A або 0')),
                    array_keys(SupplierProfileForm::translated(SupplierProfileForm::columnLabels())),
                    array_values(SupplierProfileForm::translated(SupplierProfileForm::columnLabels())),
                )),
                Select::make('column_map.quantity_mode')->label(fn () => __('Як рахувати кількість'))
                    ->options(SupplierProfileForm::translated(SupplierProfileForm::quantityModes()))
                    // P-661: the field below appears and disappears with this answer, so the form has to
                    // hear it change.
                    ->live(),
                // The legacy's own sentence, word for word: SupplierProfileFormTextTest holds every text of
                // that form against a fixture, and «за фразою» is OUR mode, not its. What the phrase mode
                // takes its figure from is said in the phrase field's own hint below.
                $number(TextInput::make('default_quantity')->label(fn () => __('Стала кількість')))
                    ->helperText(__('Використовується для режимів «позначка» і «стала кількість».')),
                // P-661: shown only in the phrase mode - in the other three it would be a field that
                // changes nothing, and a profile form with 40 of those is already the hard thing to read.
                Textarea::make('column_map.stock_markers')->label(fn () => __('Фрази «є в наявності»'))->rows(2)
                    ->visible(fn (Get $get): bool => $get('column_map.quantity_mode') === StockSyncQuantity::Marker->value)
                    ->helperText(__('Для режиму «за фразою»: значення колонки кількості, які означають «товар є» — наприклад «В наявності». Одна фраза в рядок; кома й крапка з комою теж розділяють. Регістр і зайві пробіли не важливі. Такий рядок отримує кількість із поля «Стала кількість»; будь-яке інше значення (зокрема «Немає в наявності» і порожня комірка) — 0. Не названо жодної фрази — профіль зберігається режимом «позначка», бо порівнювати нема з чим.')),
            ]),

            Section::make(__('Що записувати в каталог'))->collapsible()->columnSpanFull()->schema([
                // No column behind it: P-485 dropped `stock_id` (we keep one stock per variant, P-483). Shown, because
                // the legacy form has it, but with the one value there is, and never written.
                Select::make('stock')->label(fn () => __('Склад'))->options(array_map(fn (string $text): string => __($text), self::STOCK_OPTIONS))->default(0)
                    ->disabled()->dehydrated(false),
                TextInput::make('price_multiplier')->label(fn () => __('Коефіцієнт ціни'))
                    ->helperText(__('Ціна з файлу залишків множиться на це число. Для файлів у валюті — курс.')),
                Select::make('column_map.price_round_mode')->label(fn () => __('Округлення ціни'))
                    ->options(SupplierProfileForm::translated(SupplierProfileForm::roundModes()))
                    ->helperText(__('Як округлювати ціну нових товарів. Це правило діє і в Імпорті, і у «Виправленні… цін». «Як у файлі» — ціна з файлу залишків без зміни (лише знаки після коми нижче).')),
                $number(TextInput::make('column_map.price_round_step')->label(fn () => __('Крок округлення (грн)')))
                    ->helperText(__('Для режимів «до найближчого / вгору / вниз»: кратність у гривнях (1, 10, 50, 100).')),
                $number(TextInput::make('price_round')->label(fn () => __('Знаків після коми')))
                    ->helperText(__('Для режиму «Як у файлі»: скільки знаків після коми лишати (0 — ціла гривня).')),
                Fieldset::make(__('Дії'))->schema([
                    Checkbox::make('update_stock')->label(fn () => __('Оновлювати наявність')),
                    Checkbox::make('update_price')->label(fn () => __('Оновлювати ціну')),
                    Checkbox::make('zero_missing')->label(fn () => __('Обнуляти залишок того, чого немає в файлі')),
                ]),
                Html::make(new HtmlString(__('<p>Основне призначення цієї вкладки — <strong>залишки по складу</strong>. «Обнуляти залишок…» означає: будь-який <strong>новий</strong> товар бренду, якого немає в поточному файлі, отримає залишок 0 (вживані та товари з порожнім штрихкодом не чіпаються). Увімкніть лише якщо файл містить <strong>увесь</strong> асортимент бренду — інакше вимкніть, щоб не обнулити те, чого просто нема в цьому файлі.</p>'))),
            ]),

            Section::make(__('Правила назв варіантів'))->collapsible()->columnSpanFull()->schema([
                Html::make(fn (?StockSyncSupplier $record): HtmlString => self::rulesCard($record)),
                Text::make(__('Картка вище — збережений стан. Зміни в полях нижче зʼявляться в ній після «Зберегти».')),
                Actions::make([
                    Action::make('globalColorDictionary')->label(fn () => __('Глобальний словник кольорів'))->color('gray')->size('sm')
                        ->modalHeading(__('Глобальний словник кольорів'))
                        ->modalContent(fn () => view('filament.suppliers.global-color-dictionary', [
                            'aliases' => ColorDictionary::aliases(),
                            'defaultSide' => SupplierProfileForm::translated(SupplierProfileForm::shortSideModes())[ColorDictionary::defaultSideMode()],
                        ]))
                        ->modalSubmitAction(false)->modalCancelActionLabel(__('Закрити')),
                ])->key('colorDictionary'),
                Textarea::make('color_aliases_text')->label(fn () => __('Синоніми кольорів'))->rows(3)
                    ->helperText(__('Один запис на рядок: написання у файлі = канонічний колір. Наприклад: biege=beige, салатовий=lime.')),
                Select::make('short_side_mode')->label(fn () => __('Короткі L/R'))->options(SupplierProfileForm::translated(SupplierProfileForm::shortSideModes()))
                    ->helperText(__('Чи вважати окрему літеру L/R лівим або правим варіантом. Явні «L лівий» і «R правий» розпізнаються завжди.')),
                Textarea::make('brand_overrides_text')->label(fn () => __('Правила окремих брендів'))->rows(4)
                    ->helperText(__('Один бренд на рядок: Бренд | синонім=колір, ... | never/sleeping_bags/always. Ці правила доповнюють профіль.')),
            ]),

            Section::make(__('Товари б/в'))->columnSpanFull()->schema([
                Fieldset::make(__('Оновлення'))->schema([
                    Checkbox::make('used_update')->label(fn () => __('Оновлювати ціну вживаного варіанта того самого товару')),
                ]),
                TextInput::make('used_multiplier')->label(fn () => __('Частка від РРЦ'))
                    ->helperText(__('Ціна б/в = РРЦ × цей коефіцієнт. Наявність вживаних товарів не змінюється.')),
                $number(TextInput::make('used_round')->label(fn () => __('Округлення вгору кратно')))
                    ->helperText(__('100 — округлити до сотні вгору. 0 — до цілого.')),
            ]),

            // P-686: which of OUR attributes a supplier's characteristic name stands for. Folded: a profile of this
            // length is read by its other blocks far more often, and the map only matters to a supplier with an enricher.
            Section::make(__('Мапінг характеристик'))->collapsible()->collapsed()->columnSpanFull()->schema([
                Text::make(__('Яку нашу характеристику означає назва характеристики з файлу постачальника. Лише для показу у вікні «Створити товар»: значення в товар поки не записуються. Назви, яких тут немає, пропускаються.')),
                Repeater::make('attribute_map_rows')->label(fn () => __('Мапінг характеристик'))->hiddenLabel()
                    ->compact()->addActionLabel(__('Додати відповідність'))->defaultItems(0)->reorderable(false)
                    ->schema([
                        TextInput::make('param')->label(fn () => __('Назва в файлі постачальника'))->required()->maxLength(190),
                        Select::make('attribute')->label(fn () => __('Наша характеристика'))->required()
                            ->options(fn (?StockSyncSupplier $record): array => SupplierAttributeMap::options($record))->searchable(),
                    ])->columns(2),
            ]),

            // 125 px, but full width all the same: its picklist is two lists with the arrows between them,
            // a three-column grid that has nothing to gain from half a screen.
            Section::make(__('Бренди постачальника'))->columnSpanFull()->schema(self::brandsPicklist()),
        ]);
    }

    /**
     * The two lists with two arrows between them. The legacy keeps the added brands in its draft and the two
     * <select multiple> only hold what is picked; same here: `brands` is the saved list, the two selects are
     * picks (never written), and an arrow moves the picks across.
     *
     * @return list<Component>
     */
    private static function brandsPicklist(): array
    {
        $added = fn (Get $get): array => array_values(array_filter((array) $get('brands'), 'is_string'));
        $available = fn (Get $get): array => array_values(array_diff(CatalogueBrands::all(), $added($get)));
        $options = fn (array $list): array => array_combine($list, $list) ?: [];
        $hasCatalogue = fn (): bool => CatalogueBrands::all() !== [];

        return [
            Hidden::make('brands'),
            Text::make(__('У каталозі не знайдено значень характеристики «Бренд».'))->visible(fn () => ! $hasCatalogue()),
            Grid::make(['default' => 1, 'md' => 3])->visible($hasCatalogue)->schema([
                NativeMultiSelect::make('brands_picked_added')->label(fn () => __('Додані до постачальника'))->dehydrated(false)
                    ->options(fn (Get $get): array => $options($added($get))),
                Actions::make([
                    Action::make('brandAdd')->label('←')->tooltip(__('Додати виділені'))->color('gray')
                        ->action(function (Get $get, Set $set) use ($added): void {
                            $set('brands', array_values(array_unique([...$added($get), ...array_values((array) $get('brands_picked_available'))])));
                            $set('brands_picked_available', []);
                        }),
                    Action::make('brandRemove')->label('→')->tooltip(__('Прибрати виділені'))->color('gray')
                        ->action(function (Get $get, Set $set) use ($added): void {
                            $set('brands', array_values(array_diff($added($get), (array) $get('brands_picked_added'))));
                            $set('brands_picked_added', []);
                        }),
                ])->key('brandMover'),
                NativeMultiSelect::make('brands_picked_available')->label(fn () => __('Доступні бренди (каталог)'))->dehydrated(false)
                    ->options(fn (Get $get): array => $options($available($get))),
            ]),
            Text::make(__('Виділи бренди праворуч і натисни «←», щоб додати (або «→», щоб прибрати). Це значення характеристики «Бренд» товарів — за ними працюють імпорт і звірка. Не забудь «Зберегти профіль».'))
                ->visible($hasCatalogue),
        ];
    }

    /** The legacy's `variantRulesCardHtml()`: what is SAVED (a new profile shows the blank). */
    private static function rulesCard(?StockSyncSupplier $record): HtmlString
    {
        $state = SupplierProfileForm::state($record);
        $rules = SupplierProfileForm::sanitizeVariantRules($record?->variant_rules ?? []);
        $sides = SupplierProfileForm::translated(SupplierProfileForm::shortSideModes());
        $brands = $state['brands'];
        $n = count($brands);
        $mod10 = $n % 10;
        $mod100 = $n % 100;
        $word = ($mod10 === 1 && $mod100 !== 11) ? __('бренд')
            : (($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) ? __('бренди') : __('брендів'));

        $overrides = [];
        foreach ($rules['brand_overrides'] as $brand => $rule) {
            $overrides[] = [
                'brand' => (string) $brand,
                'side' => $sides[$rule['short_side_mode']] ?? $rule['short_side_mode'],
                'aliases' => implode(', ', array_map(fn ($a, $c) => $a.'='.$c, array_keys($rule['color_aliases']), $rule['color_aliases'])),
            ];
        }

        return new HtmlString(view('filament.suppliers.variant-rules-card', [
            'name' => $record?->name ?: __('Новий постачальник'),
            'code' => $record?->code ?? '',
            'brands' => $brands,
            'brandsWord' => $word,
            'aliases' => implode(', ', array_map(fn ($a, $c) => $a.'='.$c, array_keys($rules['color_aliases']), $rules['color_aliases'])),
            'sideLabel' => $sides[$rules['short_side_mode']] ?? $rules['short_side_mode'],
            'overrides' => $overrides,
        ])->render());
    }

    /** The result of "Перевірити джерело", next to the button: the legacy's text, green or red. */
    public static function probeLine(object $livewire): HtmlString
    {
        $probe = $livewire->probeResult ?? null;
        if (! is_array($probe)) {
            return new HtmlString('');
        }

        return new HtmlString('<span style="color:'.($probe['ok'] ? '#15803d' : '#b91c1c').'">'.e(self::probeSentence($probe)).'</span>');
    }

    /**
     * P-530: ONE sentence, said twice. The line beside the button and the panel's notification must not be able to
     * drift apart - the owner pressed the button on a profile whose entrance works, saw nothing, and read that as
     * broken. What may be in it is P-487's: {@see PriceListFetcher::probe()} answers with a REASON, never with the
     * library's error text, so no url with credentials, no login and no password can reach this string.
     *
     * @param  array{ok: bool, reason: string, message: string, name: string, size: int, sheets: list<string>}  $probe
     */
    public static function probeSentence(array $probe): string
    {
        return $probe['ok']
            ? $probe['message'].' '.$probe['name'].($probe['sheets'] !== [] ? ' · '.__('аркуші').': '.implode(', ', $probe['sheets']) : '')
            : $probe['message'];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading(__('Профілів ще немає'))
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('sort')->orderBy('name'))
            ->columns([
                // The legacy's list is the name with the code under it.
                TextColumn::make('name')->label(fn () => __('Назва'))->description(fn (StockSyncSupplier $record): string => $record->code),
                TextColumn::make('code')->label(fn () => __('Код'))->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_enabled')->label(fn () => __('Увімкнений'))->boolean()->toggleable(),
                TextColumn::make('auth_type')->label(fn () => __('Вхід'))->toggleable()
                    ->formatStateUsing(fn ($state): string => SupplierProfileForm::translated(SupplierProfileForm::authTypes())[$state instanceof StockSyncAuth ? $state->value : (string) $state] ?? (string) $state),
                TextColumn::make('credentials')->label(fn () => __('Доступи'))->toggleable()
                    ->state(fn (StockSyncSupplier $record): string => self::hasCredentials($record) ? __('є') : __('немає')),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockSyncSuppliers::route('/'),
            'create' => CreateStockSyncSupplier::route('/create'),
            'edit' => EditStockSyncSupplier::route('/{record}/edit'),
            // P-534: the runs. Pages of THIS resource, so they live under the power that opens the profiles.
            'runs' => ListStockSyncRuns::route('/runs'),
            'run' => ViewStockSyncRun::route('/runs/{record}'),
        ];
    }
}
