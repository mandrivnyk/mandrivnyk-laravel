<?php

namespace App\Modules\Content\Filament\Resources\StaticPages;

use App\Access\PowerLayout;
use App\Filament\Resources\SentenceCaseResource;
use App\Modules\Content\Filament\Resources\StaticPages\Pages\EditStaticPage;
use App\Modules\Content\Filament\Resources\StaticPages\Pages\ListStaticPages;
use App\Modules\Content\Models\StaticPage;
use App\Modules\Content\Models\StaticPageEvent;
use App\Modules\Content\OurPages;
use App\Modules\Rental\ShopTime;
use App\Support\LanguageNames;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/tasks/P-550: the texts of the site's pages (Rules, FAQ, Delivery ...), one row per page, two languages in the form.
 *
 * THE CONTENT IS HTML AS HTML. A plain textarea, no visual editor: the FAQ is 24 KB of markup and a converter would
 * rewrite it. What is stored is what was typed, byte for byte ({@see EditStaticPage}). The ADDRESS of each language
 * is shown and not edited: the addresses are in the SEO snapshot (P-03), and a page moving would be a 404 for whoever has
 * the old one.
 *
 * A page edited here is OURS ({@see OurPages}); the import no longer writes it and the reconciliation
 * no longer compares it. There is no create and no delete: the ten pages are the ten the legacy had, and a new page is a
 * route and a decision, not a form.
 */
class StaticPageResource extends SentenceCaseResource
{
    protected static ?string $model = StaticPage::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Текстові сторінки');
    }

    // A setup screen: the one group of them, after the supplier profiles (903). SetupMenuGroupTest pins both lists.
    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('Наладка');
    }

    protected static ?int $navigationSort = 904;

    public static function getModelLabel(): string
    {
        return __('сторінку');
    }

    public static function getPluralModelLabel(): string
    {
        return __('текстові сторінки');
    }

    /** P-248 / ADR 0031: the screen lives under exactly one power, `Power::Setup`; see {@see PowerLayout::homes()}. */
    public static function canAccess(): bool
    {
        return PowerLayout::opens(auth()->user(), self::class);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /**
     * The languages of the form, in the order they are shown - `config('locales.content')` since P-674.
     *
     * The words come from {@see LanguageNames}, so Russian is «Русский» here as it is on the catalogue
     * tabs; this screen used to say «Російська», and the two spellings of one language were a thing no
     * reader could see at once, because they sat in different files.
     *
     * @return array<string, string> locale => endonym
     */
    public static function locales(): array
    {
        return LanguageNames::content();
    }

    public static function form(Schema $schema): Schema
    {
        $sections = [];
        foreach (self::locales() as $locale => $word) {
            $has = fn (?StaticPage $record): bool => $record?->translations->contains('locale', $locale) ?? false;
            // P-639 (the owner, 08.11): each language's block is the whole text of a page - measured 1333 px
            // on 1600 - and a form of two of them cannot be seen at once. They fold.
            $sections[] = Section::make($word)->collapsible()->schema([
                Text::make(__('Перекладу цією мовою немає, і форма його не вигадує.'))
                    ->visible(fn (?StaticPage $record): bool => ! $has($record)),
                // Plain text, not a disabled field: a field's value reaches the browser through the component's state, and the
                // address must be on the page for whoever reads it. Nothing named `slug` is in the form, so nothing can move it.
                Text::make(fn (?StaticPage $record): string => __('Адреса (змінити не можна):').' '.($record?->translations->firstWhere('locale', $locale)?->slug ?? ''))
                    ->visible($has),
                Text::make(__('Адреса стоїть у знімку SEO: сторінка, що переїхала, дала б 404 тому, хто має стару.'))->visible($has),
                TextInput::make($locale.'.name')->label(fn () => __('Назва (заголовок на сторінці)'))->required()->maxLength(255)->visible($has),
                TextInput::make($locale.'.title')->label(fn () => __('SEO-заголовок'))->maxLength(255)->visible($has),
                Textarea::make($locale.'.description')->label(fn () => __('Опис (meta description)'))->rows(3)->visible($has),
                Textarea::make($locale.'.content')->label(fn () => __('Вміст (HTML як є)'))->rows(30)->visible($has)
                    ->helperText(__('Розмітка зберігається побайтово, як введено: без редактора, без перетворень.'))
                    ->extraInputAttributes(['spellcheck' => 'false', 'style' => 'font-family: ui-monospace, monospace; font-size: 0.85rem; tab-size: 4;']),
            ]);
        }

        return $schema->components([
            // P-656 (04.12): full width, and the two language blocks pair below it. The P-639 guard measured
            // this screen as «no columns at all» and so never saw that «Публікація» - two checkboxes, 217 px -
            // stood in the left column with 1140 px of nothing under it while «Українська» filled the right.
            // The blind spot was the guard's, not this screen's: see `AdminFormsAreCompactTest`.
            Section::make(__('Публікація'))->columnSpanFull()->schema([
                Checkbox::make('is_published')->label(fn () => __('Сторінку опубліковано')),
                // P-597: ONE switch for BOTH places on purpose - the strip above the header (P-583) and the column
                // of the footer (P-584) show the same set, and splitting the switch is how two lists of one thing
                // begin. The order is the order of this list (`sort`), which the table below lets him drag.
                Checkbox::make('in_info_strip')->label(fn () => __('Показувати у смужці інфо-лінків і у футері'))
                    ->helperText(__('Обидва місця беруть один набір. Неопублікована сторінка й сторінка без перекладу цією мовою не показуються в жодному разі.')),
            ]),
            ...$sections,
        ]);
    }

    /** Who and when edited the page last, in words; "—" for a page nobody has edited here. */
    public static function lastEdit(StaticPage $page): string
    {
        $event = StaticPageEvent::query()->with('actor')->where('static_page_id', $page->id)->latest('occurred_at')->latest('id')->first();

        return $event === null ? '—' : ShopTime::format($event->occurred_at).', '.$event->actorLabel();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            // P-597: the place of a page in the strip and in the footer is its place in THIS list, so the list is
            // the thing he drags - no second order to keep in step with the first.
            ->reorderable('sort')
            ->modifyQueryUsing(fn ($query) => $query->with('translations'))
            ->columns([
                TextColumn::make('name')->label(fn () => __('Сторінка'))
                    ->state(fn (StaticPage $record): string => (string) ($record->translations->firstWhere('locale', 'uk') ?? $record->translations->first())?->name)
                    ->description(fn (StaticPage $record): string => (string) ($record->translations->firstWhere('locale', 'uk') ?? $record->translations->first())?->slug),
                TextColumn::make('languages')->label(fn () => __('Мови'))->toggleable()
                    ->state(fn (StaticPage $record): string => $record->translations->pluck('locale')->sort()->map(fn (string $l) => strtoupper($l))->implode(', ')),
                IconColumn::make('is_published')->label(fn () => __('Опубліковано'))->boolean()->toggleable(),
                IconColumn::make('in_info_strip')->label(fn () => __('У смужці й футері'))->boolean()->toggleable(),
                TextColumn::make('edited')->label(fn () => __('Остання правка'))->toggleable()
                    ->state(fn (StaticPage $record): string => self::lastEdit($record)),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStaticPages::route('/'),
            'edit' => EditStaticPage::route('/{record}/edit'),
        ];
    }
}
