<?php

namespace App\Modules\Rental\Filament\Resources\CatalogueCategories;

use App\Filament\Resources\SentenceCaseResource;
use App\Modules\Rental\Catalogue\CatalogueJournal;
use App\Modules\Rental\Deletion\DeletionGuard;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\CreateCatalogueCategory;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\EditCatalogueCategory;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\ListCatalogueCategories;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueEvent;
use App\Modules\Rental\ShopTime;
use App\Modules\Sites\Support\CategoryIcons;
use App\Support\LanguageNames;
use App\Support\LocalizedName;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;

class CatalogueCategoryResource extends SentenceCaseResource
{
    protected static ?string $model = CatalogueCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Категорії');
    }

    public static function getModelLabel(): string
    {
        return __('категорія');
    }

    public static function getPluralModelLabel(): string
    {
        return __('категорії');
    }

    /**
     * docs/architecture/rental-schema.md, "Каталог": tree via `parent_id`
     * (nullable — a root has no parent), `sort`, `is_active`, and a
     * translations pair with the same `(entity_id, locale)` shape as
     * products (ADR 0009). No pricing or availability fields here — those
     * belong to `catalogue_products`/`rental_tariffs`, out of this card's scope.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                // P-113: the name is what says which category this is, so the
                // language tabs come first; the picture, a thing of the edit page
                // only, comes last.
                // P-674 (ADR 0041): one tab per language of `config('locales.content')`, in its order.
                // Two of them were written out here, and a third would have had to be written out too.
                Tabs::make(__('Переклади'))
                    ->tabs(array_values(array_map(
                        fn (string $locale, string $endonym) => Tab::make($locale)
                            ->label($endonym)
                            // The badge says «немає» for a language this record has no row in - the
                            // normal state of a new language, not a fault (ADR 0009: a missing
                            // translation is never invented from another).
                            ->badge(fn (?CatalogueCategory $record) => ($record && ! $record->translations->firstWhere('locale', $locale)) ? __('немає') : null)
                            ->badgeColor('warning')
                            ->schema(static::translationFieldset($locale)),
                        array_keys(LanguageNames::content()),
                        array_values(LanguageNames::content()),
                    ))),

                // P-639: «Основне» passed 600 px when P-643 gave it the upload field (477 -> 684 measured on
                // 1600), and the rule of that card says a block taller than a window folds. Its own guard
                // is what caught this one.
                Section::make(__('Основне'))
                    ->collapsible()
                    ->schema([
                        Select::make('parent_id')
                            ->label(fn () => __('Батьківська категорія'))
                            ->options(
                                fn (?CatalogueCategory $record) => CatalogueCategory::query()
                                    ->when($record, fn (Builder $query) => $query->whereKeyNot($record->id))
                                    ->with('translations')
                                    ->get()
                                    ->mapWithKeys(fn (CatalogueCategory $category) => [
                                        $category->id => static::categoryLabel($category),
                                    ])
                            )
                            ->searchable()
                            ->native(false),
                        TextInput::make('slug')
                            ->label(fn () => __('Адреса (slug)'))
                            ->helperText(__('Останній сегмент адреси категорії; повний шлях будується з батьківських. Унікальний серед усіх категорій.'))
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->validationMessages([
                                'required' => __('Вкажіть адресу категорії: без неї категорія не матиме сторінки на сайті.'),
                                'unique' => __('Така адреса вже є в іншої категорії: адреса має бути унікальною серед усіх категорій.'),
                                'max' => __('Адреса задовга: не більше 255 символів.'),
                            ]),
                        // P-632 (the owner, 07.11): the sign this section wears beside its name in the side
                        // catalogue of the storefront. Here and not in the language tabs beside the short
                        // name, because a tent is a tent in both languages; the list is `CategoryIcons`, the
                        // one place that knows which drawings the sprite holds. Empty is the ordinary state
                        // and then the row is the text it has always been.
                        Select::make('icon')
                            ->label(fn () => __('Іконка (бічний каталог)'))
                            ->options(CategoryIcons::options())
                            ->searchable()
                            ->native(false)
                            ->placeholder(__('Без іконки')),
                        // P-643 (the owner, 08.11): his own drawing for this section, which the storefront
                        // shows INSTEAD of the one above. Two fields and not one: clearing this hands the
                        // section back to its glyph, with nothing else to put back. Beside the select and
                        // not under it - the layout rule of P-639 asks short things to pair up.
                        FileUpload::make('icon_image')
                            ->label(fn () => __('Своя іконка'))
                            ->image()
                            ->acceptedFileTypes(['image/svg+xml', 'image/png'])
                            ->disk('public')
                            ->directory('catalogue-icons')
                            ->maxSize(256)
                            ->helperText(__('SVG або PNG, до 256 КБ. Якщо завантажена — показується вона, а не вибраний вище гліф. Прибрати файл — повернеться гліф.')),
                        Toggle::make('is_active')
                            ->label(fn () => __('Активна'))
                            ->default(true),
                        // P-634 (the owner, 07.11): the block «Популярні категорії» of the home page is
                        // built from this flag (P-326) and the column has been there all along - it simply
                        // had no field, so the set could only be changed in the database. The order and the
                        // cap of six are the home page's own and are not touched here.
                        Toggle::make('show_on_homepage')
                            ->label(fn () => __('Показувати на головній'))
                            ->helperText(__('Категорія потрапляє в блок «Популярні категорії» на головній. Там показано перші шість у порядку каталогу.')),
                        TextInput::make('legacy_id')
                            ->label(fn () => __('ID у легасі'))
                            ->numeric()
                            ->disabled()
                            ->dehydrated(false),
                    ])
                    ->columns(2),

                // P-51: the category's one picture, edit page only (a category
                // being created has none yet). P-57: upload, replace and remove
                // are the buttons in the view (`ManagesCategoryImage`).
                Section::make(__('Зображення'))
                    ->visible(fn (?CatalogueCategory $record): bool => $record !== null)
                    ->schema([
                        View::make('filament.rental.catalogue.category-image')
                            ->viewData(fn (?CatalogueCategory $record): array => [
                                'image' => $record?->image,
                                'alt' => $record ? static::categoryLabel($record) : '',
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
                ->rule("required_with:data.translations.{$locale}.summary,data.translations.{$locale}.description,data.translations.{$locale}.seo_title,data.translations.{$locale}.seo_description,data.translations.{$locale}.seo_keywords")
                ->maxLength(255),
            Textarea::make("translations.{$locale}.summary")
                ->label(fn () => __('Анонс')),
            Textarea::make("translations.{$locale}.description")
                ->label(fn () => __('Опис')),
            TextInput::make("translations.{$locale}.seo_title")
                ->label(fn () => __('SEO-заголовок'))
                ->maxLength(255),
            Textarea::make("translations.{$locale}.seo_description")
                ->label(fn () => __('SEO-опис')),
            Textarea::make("translations.{$locale}.seo_keywords")
                ->label(fn () => __('SEO-ключові слова')),
        ];
    }

    /**
     * P-113: the page title and the breadcrumb of an existing category are
     * its name, not the model label.
     */
    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        if (! $record instanceof CatalogueCategory) {
            return null;
        }

        $record->loadMissing('translations');

        return static::categoryLabel($record);
    }

    public static function categoryLabel(CatalogueCategory $category): string
    {
        return LocalizedName::of($category->translations) ?? "#{$category->id}";
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['parent.translations', 'translations']))
            ->columns([
                TextColumn::make('name')
                    ->label(fn () => __('Назва'))
                    ->state(fn (CatalogueCategory $record) => static::categoryLabel($record))
                    ->searchable(
                        query: fn (Builder $query, string $search) => $query->whereHas(
                            'translations',
                            fn (Builder $q) => $q->where('name', 'like', "%{$search}%")
                        ),
                    ),
                TextColumn::make('parent.id')
                    ->label(fn () => __('Батьківська категорія'))
                    ->state(fn (CatalogueCategory $record) => $record->parent ? static::categoryLabel($record->parent) : null)
                    ->placeholder(__('— корінь —'))
                    ->toggleable(),
                TextColumn::make('sort')
                    ->label(fn () => __('Сортування'))
                    ->numeric()
                    ->sortable()
                    ->toggleable(),
                IconColumn::make('is_active')
                    ->label(fn () => __('Активна'))
                    ->boolean()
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
                //
            ])
            ->recordActions([
                EditAction::make(),
                // P-279: the journal of this category, in a window; the words are the labels of the form.
                Action::make('journal')->label(fn () => __('Журнал'))->icon(Heroicon::OutlinedClipboardDocumentList)->color('gray')
                    ->modalHeading(fn (CatalogueCategory $record) => __('Журнал категорії «:name»', ['name' => static::categoryLabel($record)]))
                    ->modalContent(fn (CatalogueCategory $record) => view('filament.rental.catalogue.journal', ['journal' => CatalogueJournal::about(CatalogueEvent::CATEGORY, $record->id)]))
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
     * docs/tasks/P-24-delete-guards.md's rule for mass actions (from
     * P-09): reports how many were deleted and how many skipped, and why —
     * plus, same as the single-category card, the non-blocking effect
     * (`CategoryBulkWarnings`, just the pivot-link count since
     * docs/tasks/P-27-category-children.md moved children into the
     * blockers) named in the confirmation before it happens.
     */
    protected static function deleteBulkAction(): DeleteBulkAction
    {
        return DeleteBulkAction::make()
            ->modalDescription(fn (EloquentCollection $records): ?string => DeletionGuard::categoryBulkWarnings($records)->sentence())
            ->action(function (EloquentCollection $records): void {
                $records->load('translations');
                $titles = $records->mapWithKeys(fn (CatalogueCategory $category) => [$category->id => static::categoryLabel($category)]);
                $result = DeletionGuard::deleteMany(
                    $records,
                    fn (CatalogueCategory $category) => DeletionGuard::forCategory($category),
                );
                // P-279: a line for each category that really went (a blocked one is still there).
                foreach ($records->reject(fn (CatalogueCategory $category) => $category->exists) as $gone) {
                    CatalogueJournal::deleted(auth()->user(), CatalogueEvent::CATEGORY, $gone->id, $titles[$gone->id]);
                }

                Notification::make()
                    ->title(__('Видалення категорій'))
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
            'index' => ListCatalogueCategories::route('/'),
            'create' => CreateCatalogueCategory::route('/create'),
            'edit' => EditCatalogueCategory::route('/{record}/edit'),
        ];
    }
}
