<?php

namespace App\Modules\Rental\Filament\Pages;

use App\Access\PowerLayout;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Settings\ClosedDatesEditor;
use App\Modules\Rental\Settings\ShopSettingsJournal;
use App\Modules\Rental\ShopTime;
use App\Support\LanguageNames;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/**
 * docs/tasks/P-93-shop-settings.md: the five general settings of the rental
 * shop (the name in two locales, P-108) and, since P-149, the deposit rule. The price rules are not editable on this page.
 *
 * Who edits: full access (ADR 0028), the same trust as orders, because the
 * order number format changes what every order reads as. No role, no page
 * and no menu entry. Filament re-checks `canAccess()` on every Livewire call
 * (the page's `booted` hook), so a role withdrawn after the page was opened
 * stops the save as well; a test holds that.
 */
class ShopSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Налаштування прокату');
    }

    /** P-153: the setup lives in one group, after the daily work and before the instruction and the project. */
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('Наладка');
    }

    protected static ?int $navigationSort = 890;

    public function getTitle(): string|Htmlable
    {
        return __('Налаштування прокату');
    }

    protected static ?string $slug = 'shop-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** P-548: the stored mark is the copy shipped in public/, which an upload field cannot show; empty on screen then means "leave it", not "our vector". */
    public bool $markIsShipped = false;

    public static function canAccess(): bool
    {
        return PowerLayout::opens(auth()->user(), self::class);
    }

    public function mount(): void
    {
        $row = RentalShopSetting::current();

        $this->markIsShipped = str_starts_with((string) $row->brand_mark, '/');

        $this->form->fill($row->only([
            'phone', 'sender_email', 'brand_mark', 'hours_mode', 'hours_days', 'hours_from', 'hours_to', 'order_number_format',
            'deposit_document_percent', 'deposit_documents', 'deposit_forms', 'term_format', 'term_days_place', 'list_grid', 'term_tones', 'term_repeat', 'weekend_enabled',
        ]) + self::namesOf($row) + ['blocked_dates' => ClosedDatesEditor::forForm()] + ShopSettingsJournal::termsOf($row));

        if ($this->markIsShipped) {
            $this->data['brand_mark'] = null;
        }
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema->statePath('data');
    }

    public function form(Schema $schema): Schema
    {
        $time = fn (string $name, string $label): TextInput => TextInput::make($name)
            ->label($label)
            ->placeholder('10:00')
            ->regex('/^([01]\d|2[0-3]):[0-5]\d$/')
            ->required()
            ->maxLength(5);

        // P-153: the five blocks of P-151 read as four tabs ("Назва" and "Контакти" share one).
        // A tab is not an address and holds no state of its own: every field keeps its `data.*`
        // path, so the save below does not know the tabs exist.
        return $schema->components([
            Tabs::make('settings')->tabs([
                Tab::make(__('Назва й контакти'))->schema([
                    // P-674: one field per language of `config('locales.content')`. Russian stays REQUIRED
                    // and the others do not: the storefront's Russian pages are the ones that exist today,
                    // and a shop with no name there would have a hole in its header. An empty language is
                    // the normal state of a language nobody has written yet (ADR 0009).
                    Section::make(__('Назва'))->compact()->columns(2)->schema(array_values(array_map(
                        fn (string $locale, string $endonym) => TextInput::make('name_'.$locale)
                            // «Назва · Українська», not «Українська»: the journal quotes this label into
                            // a line of its own (P-277), where a bare endonym would not say what changed.
                            ->label(fn () => __('Назва').' · '.$endonym)
                            ->required($locale === 'ru')
                            ->maxLength(255)
                            ->helperText($locale === 'ru' ? null : __('Порожня, доки не введена: з іншої мови не підставляється.')),
                        array_keys(LanguageNames::content()),
                        array_values(LanguageNames::content()),
                    ))),
                    // P-549: two of the three lines of the storefront header (the third, where to pick up, is the location's address: Локації), one field per language; an empty one leaves no place in the header and is never filled from the other language.
                    Section::make(__('Умови в шапці вітрини'))->compact()->columns(2)->schema([
                        // P-674: delivery and payment, one field per language, grouped by TERM and not by
                        // language - the way they are read, one line of the header under the other.
                        ...self::termFields('terms_delivery', __('Доставка')),
                        ...self::termFields('terms_payment', __('Оплата'), __('Стоять у шапці кожної сторінки вітрини під рядком про самовивіз, який береться з адреси локації «shop» (екран «Локації»). Порожній рядок у шапці не показується; з іншої мови він не підставляється.')),
                    ]),
                    Section::make(__('Контакти'))->compact()->columns(2)->schema([
                        TextInput::make('phone')->label(fn () => __('Телефон'))->required()->maxLength(64)
                            ->helperText(__('Показується на вітрині і в тексті листів так, як записано.')),
                        TextInput::make('sender_email')->label(fn () => __('Пошта відправника'))->email()->required()->maxLength(255)
                            ->helperText(__('Лише налаштування: самі по собі листи від цього не розсилаються.')),
                    ]),
                    Section::make(__('Знак'))->compact()->schema([
                        FileUpload::make('brand_mark')->label(fn () => __('Знак у шапці вітрини'))
                            ->disk('public')->directory('shop')->visibility('public')
                            ->image()->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp', 'image/gif'])
                            ->maxSize(2048)
                            ->helperText(fn (): string => ($this->markIsShipped ? __('Зараз стоїть знак із чинного сайту; поле порожнє, поки ви не поставите свій файл.').' ' : __('Порожньо: стоїть наш векторний знак.').' ').__('Знак із чинного сайту — 150×137, на вітрині він стоїть шириною 150 px; свій файл роблять такої ж ширини, а для чіткості на екранах із подвійною щільністю — удвічі більшим.')),
                    ]),
                ]),
                Tab::make(__('Години роботи'))->schema([
                    Radio::make('hours_mode')
                        ->label(fn () => __('Години роботи'))
                        ->options([
                            RentalShopSetting::HOURS_ALWAYS => __('Цілодобово'),
                            RentalShopSetting::HOURS_DAYS => __('За днями'),
                        ])
                        ->required()
                        ->live(),
                    CheckboxList::make('hours_days')
                        ->label(fn () => __('Дні'))
                        ->options(RentalShopSetting::WEEKDAYS)
                        ->extraFieldWrapperAttributes(['class' => 'adm-set-days'])
                        ->required()
                        ->visible(fn (Get $get): bool => $get('hours_mode') === RentalShopSetting::HOURS_DAYS),
                    Grid::make(2)->extraAttributes(['class' => 'adm-set-pair'])
                        ->visible(fn (Get $get): bool => $get('hours_mode') === RentalShopSetting::HOURS_DAYS)
                        ->schema([
                            $time('hours_from', __('З'))
                                ->visible(fn (Get $get): bool => $get('hours_mode') === RentalShopSetting::HOURS_DAYS),
                            $time('hours_to', __('До'))
                                ->visible(fn (Get $get): bool => $get('hours_mode') === RentalShopSetting::HOURS_DAYS)
                                ->rule(fn (Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                                    if (is_string($value) && is_string($get('hours_from')) && $value <= $get('hours_from')) {
                                        $fail(__('Кінець має бути пізніше за початок.'));
                                    }
                                }),
                        ]),
                ]),
                Tab::make(__('Замовлення'))->schema([
                    TextInput::make('order_number_format')
                        ->label(fn () => __('Формат номера замовлення'))
                        ->required()
                        ->maxLength(64)
                        ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                            if (! is_string($value) || substr_count($value, RentalShopSetting::ORDER_ID_PLACEHOLDER) !== 1) {
                                $fail(__('Формат має містити :placeholder рівно один раз.', ['placeholder' => RentalShopSetting::ORDER_ID_PLACEHOLDER]));
                            }
                        })
                        ->helperText(__('Лише показ: у базі номер лишається числом. Пошук знаходить і число, і номер із префіксом.')),
                ]),
                Tab::make(__('Застава'))->schema([
                    // P-149: the deposit rule. New orders copy it; orders already made keep what they copied.
                    TextInput::make('deposit_document_percent')
                        ->label(fn () => __('Застава: частка грішми, коли залишено документ, %'))
                        ->extraFieldWrapperAttributes(['class' => 'adm-set-narrow'])
                        ->numeric()->integer()->minValue(0)->maxValue(100)
                        ->required()
                        ->helperText(__('50 — половина (чинне правило). Зміна діє на нові замовлення; створені лишаються, як були.')),
                    TagsInput::make('deposit_documents')
                        ->label(fn () => __('Застава: прийнятні документи'))
                        ->required()
                        ->helperText(__('Кожен документ — окремий запис (Enter).')),
                    TagsInput::make('deposit_forms')
                        ->label(fn () => __('Застава: форми внеску'))
                        ->required()
                        ->helperText(__('Готівка, переказ на рахунок тощо. Документ — не форма внеску, а те, що зменшує суму.')),
                ]),
                Tab::make(__('Вигляд строку'))->schema([
                    // P-285: a closed list, each with its live example (the same code that writes the screens writes the example).
                    Radio::make('term_format')
                        ->label(fn () => __('Як писати строк'))
                        ->options(self::termFormatLabels())
                        ->descriptions(self::termFormatExamples())
                        ->helperText(__('Один день — одна дата; різні роки — обидві дати повні; різні місяці згортають лише рік. Журнали подій пишуться по-старому в будь-якому разі. Рік у заголовку працює, коли всі строки таблиці одного року; інакше рік пишуть самі клітинки.')),
                    Radio::make('term_days_place')
                        ->label(fn () => __('Де писати довжину строку'))
                        ->options([
                            RentalShopSetting::DAYS_UNDER => __('Другим рядком'),
                            RentalShopSetting::DAYS_INLINE => __('У тому самому рядку'),
                        ])
                        ->descriptions([
                            RentalShopSetting::DAYS_UNDER => __('20.08 — 29.08.2026, нижче (9 днів)'),
                            RentalShopSetting::DAYS_INLINE => __('20.08 — 29.08.2026 (9 днів)'),
                        ]),
                    // P-287: a plain tick; off means no colour at all, on means P-267 as it was.
                    Checkbox::make('term_tones')
                        ->label(fn () => __('Підсвічувати строки'))
                        ->helperText(__('Увімкнено: різні строки в одному замовленні — різними кольорами, однакові — одним. Вимкнено: жодного кольору. Замовлення, де всі строки однакові, не фарбується в жодному стані.')),
                    Radio::make('term_repeat')
                        ->label(fn () => __('Однаковий строк'))
                        ->options([
                            RentalShopSetting::REPEAT_EACH => __('У кожному рядку'),
                            RentalShopSetting::REPEAT_ONCE => __('Один раз на групу'),
                        ])
                        ->descriptions([
                            RentalShopSetting::REPEAT_EACH => __('Як було досі: строк стоїть у кожній позиції.'),
                            RentalShopSetting::REPEAT_ONCE => __('Оренда (5) · 20.08 — 29.08.2026: строк у рядку групи, стовпця «Строк» у таблиці немає. Діє, лише коли строк справді один для всіх; щойно строки різні, стовпець повертається.'),
                        ]),
                ]),
                Tab::make(__('Вигляд списків'))->schema([
                    // P-286: one choice for every list of the admin (the lines are drawn by `.adm-grid`, see admin-base.css).
                    Radio::make('list_grid')
                        ->label(fn () => __('Лінії в списках'))
                        ->options([
                            RentalShopSetting::GRID_ROWS => __('Між рядками'),
                            RentalShopSetting::GRID_BOTH => __('Між рядками й стовпцями'),
                            RentalShopSetting::GRID_COLS => __('Лише між стовпцями'),
                            RentalShopSetting::GRID_NONE => __('Без ліній'),
                        ])
                        ->descriptions([
                            RentalShopSetting::GRID_ROWS => __('Як було досі: лише горизонтальні лінії.'),
                            RentalShopSetting::GRID_BOTH => __('Горизонтальні й вертикальні.'),
                            RentalShopSetting::GRID_COLS => __('Лише вертикальні.'),
                            RentalShopSetting::GRID_NONE => __('Жодної лінії; рядок через рядок лишається тлом.'),
                        ])
                        ->helperText(__('Діє на всі списки адмінки одразу: журнали, події, застава, позиції замовлення, парк, розробка. Лінія тієї самої ледь помітної барви, що й досі, товщиною 1 піксель. Після збереження сторінка перечитується.')),
                ]),
                Tab::make(__('Акція'))->schema([
                    // P-393: the one switch of the promo; the days and the billed days are not a setting.
                    Checkbox::make('weekend_enabled')
                        ->label(fn () => __('Акція «Вікенд»'))
                        ->helperText(__('Увімкнено: оренда з пʼятниці до понеділка рахується як дві доби. Вимкнено: як звичайна оренда, три доби, і на вітрині акції в розрахунку немає. Товар із власним налаштуванням акції (увімкнено чи вимкнено) йде за ним, а не за цим полем.')),
                ]),
                Tab::make(__('Закриті дні'))->schema([
                    // P-404: the days the shop gives nothing out, the same for every product; the storefront calendar reads them.
                    TagsInput::make('blocked_dates')
                        ->label(fn () => __('Закриті дні'))
                        ->placeholder('25.12.2026')
                        ->nestedRecursiveRules([fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                            if (! is_string($value) || ClosedDatesEditor::parse($value) === null) {
                                $fail(__('«:value» — не дата. Пишіть так: 25.12.2026.', ['value' => is_string($value) ? $value : '']));
                            }
                        }])
                        ->helperText(__('Порожньо — закритих днів немає. Кожен день — окремий запис (Enter), у вигляді 25.12.2026. Дні однакові для всіх товарів; на вітрині покупець бачить їх у календарі. Минулі дні лишаються в переліку, доки їх не прибрати самому.')),
                ]),
            ]),
        ]);
    }

    /** @return array<string, string> */
    private static function termFormatLabels(): array
    {
        return [
            RentalShopSetting::TERM_FULL => __('Повний'),
            RentalShopSetting::TERM_YEAR_ONCE => __('Рік один раз'),
            RentalShopSetting::TERM_YEAR_ONCE_DASH => __('Рік один раз, короткий дефіс'),
            RentalShopSetting::TERM_MONTH_ONCE => __('Місяць один раз'),
            RentalShopSetting::TERM_MONTH_WORD => __('Місяць словом'),
            RentalShopSetting::TERM_MONTH_WORD_HEAD => __('Місяць словом, рік у заголовку'),
        ];
    }

    /** @return array<string, string> the example of each, written by {@see ShopTime::span()} itself, not by hand */
    private static function termFormatExamples(): array
    {
        $examples = [];
        foreach (RentalShopSetting::TERM_FORMATS as $format) {
            $examples[$format] = ShopTime::span('2026-08-20', '2026-08-29', $format, true);
        }

        return $examples;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->extraAttributes(['class' => 'adm-set'])
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label(fn () => __('Зберегти'))->submit('save'),
                    ])->key('form-actions'),
                ]),
        ]);
    }

    /**
     * P-674: one field per language for a line of the header's terms, labelled «Доставка · Українська».
     *
     * The label names BOTH the line and the language, because the fields of two terms stand in one
     * block: a column of bare endonyms would not say which term it belongs to.
     *
     * @return list<TextInput>
     */
    private static function termFields(string $term, string $word, ?string $note = null): array
    {
        $fields = [];
        $last = array_key_last(LanguageNames::content());

        foreach (LanguageNames::content() as $locale => $endonym) {
            // The note hangs under the LAST field of the block, where it reads as a word about the whole
            // of it - and it is a field's helper text, not a component of its own, because the guard of
            // this screen walks the form asking every component its name (`ShopSettingsLayoutTest`).
            $fields[] = TextInput::make($term.'_'.$locale)
                ->label($word.' · '.$endonym)
                ->maxLength(255)
                ->helperText($locale === $last ? $note : null);
        }

        return $fields;
    }

    /**
     * The name of the shop as the form fills it, one key per language.
     *
     * @return array<string, ?string>
     */
    private static function namesOf(RentalShopSetting $row): array
    {
        $names = [];

        foreach (array_keys(LanguageNames::content()) as $locale) {
            $names['name_'.$locale] = $row->nameIn($locale);
        }

        return $names;
    }

    /**
     * P-277: the words of the journal are the ones on the screen: label and options are read from
     * the form itself, hidden fields included (the days are hidden while the mode is "always").
     *
     * @return array<string, array{label: string, options: array<array-key, string>}>
     */
    public function journalFields(): array
    {
        // P-673: in the DEFAULT language, always - a journal line is a record, and a label is now
        // `fn () => __('…')`, so it answers in whatever language it is asked in. See the same guard in
        // `JournalsCatalogueChanges::inTheDefaultLanguage()`.
        $previous = app()->getLocale();
        app()->setLocale((string) config('locales.default'));

        try {
            return $this->journalFieldsAsShown();
        } finally {
            app()->setLocale($previous);
        }
    }

    /** @return array<string, array{label: string, options: array<array-key, string>}> */
    private function journalFieldsAsShown(): array
    {
        $fields = [];
        foreach ($this->form->getFlatFields(withHidden: true) as $key => $field) {
            $fields[$key] = [
                'label' => (string) $field->getLabel(),
                'options' => method_exists($field, 'getOptions') ? array_map('strval', $field->getOptions()) : [],
            ];
        }

        return $fields;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('journal')->label(fn () => __('Журнал'))->icon(Heroicon::OutlinedClipboardDocumentList)->color('gray')
                ->modalHeading(__('Журнал налаштувань прокату'))
                ->modalContent(fn () => view('filament.rental.shop-settings-journal', ['journal' => ShopSettingsJournal::recent()]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Закрити')),
        ];
    }

    public function save(): void
    {

        $data = $this->form->getState();

        // A hidden field is not in the state: switching to "always" keeps the
        // days and the range the owner had, and only the mode changes.
        if (isset($data['hours_days'])) {
            $days = array_values(array_unique(array_map('intval', $data['hours_days'])));
            sort($days);
            $data['hours_days'] = $days;
        }

        // P-285: a radio always has a choice on the screen; a payload without one leaves what is stored, never a hole in a NOT NULL column.
        foreach (['term_format', 'term_days_place', 'list_grid', 'term_repeat', 'term_tones', 'weekend_enabled'] as $key) {
            if (($data[$key] ?? null) === null) {
                unset($data[$key]);
            }
        }

        // P-548: the shipped mark is not an upload; an untouched empty field leaves it, a file replaces it.
        if ($this->markIsShipped && empty($data['brand_mark'])) {
            unset($data['brand_mark']);
        }

        $closed = $data['blocked_dates'] ?? null; // a payload without the list leaves what is stored
        unset($data['blocked_dates']);

        $row = RentalShopSetting::current();
        $before = ShopSettingsJournal::snapshot($row);
        $gridChanged = isset($data['list_grid']) && $data['list_grid'] !== $row->list_grid;

        // The name is a translation per language, not a column: the rest is one value each (P-674).
        foreach (array_keys(LanguageNames::content()) as $locale) {
            $row->setNameIn($locale, $data['name_'.$locale] ?? null);
            unset($data['name_'.$locale]);
        }

        // P-549: the four lines of the header's terms are translations too, not columns of the row. A payload without one leaves what is stored.
        foreach (RentalShopSetting::TERMS as $term) {
            foreach (array_keys(LanguageNames::content()) as $locale) {
                if (array_key_exists("{$term}_{$locale}", $data)) {
                    $row->setTermIn($locale, $term, $data["{$term}_{$locale}"]);
                }
                unset($data["{$term}_{$locale}"]);
            }
        }

        DB::transaction(function () use ($row, $data, $before, $closed): void {
            $row->update($data);
            if ($closed !== null) {
                ClosedDatesEditor::store($closed);
            }

            // P-277: one line per setting that really changed, none when nothing did. The words are the
            // labels of this form; the comparison is of what the form shows, which includes the two names.
            ShopSettingsJournal::record(
                auth()->user(),
                $before,
                ShopSettingsJournal::snapshot(RentalShopSetting::fetch()),
                $this->journalFields(),
            );
        });

        $this->markIsShipped = str_starts_with((string) RentalShopSetting::fetch()->brand_mark, '/');

        Notification::make()->success()->title(__('Збережено'))->send();

        // P-286: the lines are chosen by a marker the layout writes into every page, so the page that was open
        // wears the old ones until it is read again; the notification above is flashed and survives the redirect.
        if ($gridChanged) {
            $this->redirect(static::getUrl());
        }
    }
}
