<?php

namespace App\Modules\Rental\Filament\Resources\RentalProducts;

use App\Modules\Rental\Enums\ProductCondition;
use App\Modules\Rental\Enums\WeekendMode;
use App\Modules\Rental\Filament\Resources\RentalCategories\RentalCategoryResource;
use App\Modules\Rental\Filament\Resources\RentalProducts\Pages\CreateRentalProduct;
use App\Modules\Rental\Filament\Resources\RentalProducts\Pages\EditRentalProduct;
use App\Modules\Rental\Filament\Resources\RentalProducts\Pages\ListRentalProducts;
use App\Modules\Rental\Models\RentalCategory;
use App\Modules\Rental\Models\RentalProduct;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class RentalProductResource extends Resource
{
    protected static ?string $model = RentalProduct::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?string $navigationLabel = 'Товари';

    protected static ?string $modelLabel = 'товар';

    protected static ?string $pluralModelLabel = 'товари';

    /**
     * The upper bound on how many day-price fields the "Сходинки тарифу"
     * section renders, regardless of `tier_count`. A guard against a typo
     * freezing the form with thousands of inputs — not a limit from the
     * schema document, which explicitly keeps `rental_tariff_tiers` open
     * beyond 14 days (see the port report).
     */
    private const MAX_RENDERED_TIERS = 60;

    /**
     * No pricing or availability logic here (card boundary: that lives in
     * App\Modules\Rental\Pricing and is not exercised by this screen).
     * `deposit_amount`, `min_rental_days` and `tariff.weekend_mode` are left
     * without a chosen option by default rather than defaulted to a value,
     * so an untouched field saves as `NULL` ("inherit"), per ADR 0014.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Основне')
                    ->schema([
                        TextInput::make('slug')
                            ->label('Slug')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        TextInput::make('article')
                            ->label('Артикул')
                            ->helperText('Порожньо — якщо в легасі товар мав кілька SKU або жодного (докладніше — в схемі каталогу)')
                            ->maxLength(255),
                        Select::make('status')
                            ->label('Статус')
                            ->options([
                                'enabled' => 'Увімкнено',
                                'disabled' => 'Вимкнено',
                            ])
                            ->required(),
                        Select::make('condition')
                            ->label('Стан')
                            ->options([
                                ProductCondition::New->value => 'Новий',
                                ProductCondition::Used->value => 'Уживаний',
                            ])
                            ->required(),
                        Select::make('rental_category_id')
                            ->label('Категорія')
                            ->helperText('Може бути порожньою — у легасі так само є товари без категорії')
                            ->options(
                                fn () => RentalCategory::query()
                                    ->with('translations')
                                    ->get()
                                    ->mapWithKeys(fn (RentalCategory $category) => [
                                        $category->id => RentalCategoryResource::categoryLabel($category),
                                    ])
                            )
                            ->searchable()
                            ->native(false),
                        TextInput::make('min_rental_days')
                            ->label('Мін. днів оренди (перевизначення)')
                            ->helperText('Порожньо — діє загальне налаштування')
                            ->numeric()
                            ->minValue(1),
                        TextInput::make('max_quantity')
                            ->label('Макс. кількість')
                            ->required()
                            ->numeric()
                            ->minValue(0),
                        TextInput::make('servicing_days')
                            ->label('Днів на обслуговування')
                            ->required()
                            ->numeric()
                            ->minValue(0),
                        TextInput::make('price')
                            ->label('Ціна нового, грн')
                            ->helperText('Скільки коштує новий товар. Запасна основа для застави, коли ціни б/в немає')
                            ->numeric()
                            ->minValue(0),
                        TextInput::make('used_price')
                            ->label('Ціна б/в, грн')
                            ->helperText('Основа для застави за замовчуванням. У легасі — найдешевший варіант із позначкою «б/в»')
                            ->numeric()
                            ->minValue(0),
                        TextInput::make('deposit_amount')
                            ->label('Застава, грн')
                            ->helperText('Порожньо = порахувати з ціни б/в, а без неї — з ціни нового; 0 = застави немає (ADR 0014). Це різні речі')
                            ->numeric()
                            ->minValue(0),
                        TextInput::make('legacy_id')
                            ->label('ID у легасі')
                            ->numeric()
                            ->disabled()
                            ->dehydrated(false),
                    ])
                    ->columns(2),

                Tabs::make('Переклади')
                    ->tabs([
                        Tab::make('uk')
                            ->label('Українська')
                            ->badge(fn (?RentalProduct $record) => ($record && ! $record->translations->firstWhere('locale', 'uk')) ? 'немає' : null)
                            ->badgeColor('warning')
                            ->schema(static::translationFieldset('uk')),
                        Tab::make('ru')
                            ->label('Русский')
                            ->badge(fn (?RentalProduct $record) => ($record && ! $record->translations->firstWhere('locale', 'ru')) ? 'немає' : null)
                            ->badgeColor('warning')
                            ->schema(static::translationFieldset('ru')),
                    ]),

                Section::make('Тариф')
                    ->schema([
                        TextInput::make('tariff.currency')
                            ->label('Валюта')
                            ->required()
                            ->default('UAH')
                            ->maxLength(3),
                        TextInput::make('tariff.price_next')
                            ->label('Ціна за кожен наступний день')
                            ->required()
                            ->numeric()
                            ->minValue(0)
                            ->default(0),
                        TextInput::make('tariff.tier_count')
                            ->label('Довжина сходів (днів)')
                            ->helperText('Після цього дня застосовується "ціна за кожен наступний день"')
                            ->required()
                            ->numeric()
                            ->minValue(0)
                            ->default(14)
                            ->live(),
                        Select::make('tariff.weekend_mode')
                            ->label('Акція вихідних')
                            ->helperText('Порожньо = успадкувати із загальних налаштувань')
                            ->options([
                                WeekendMode::Enabled->value => 'Увімкнена для цього товару',
                                WeekendMode::Disabled->value => 'Вимкнена для цього товару',
                            ]),
                    ])
                    ->columns(2),

                Section::make('Сходинки тарифу')
                    ->description('Порожнє поле означає, що сходинки на цей день немає, а не нульову ціну.')
                    ->schema(
                        fn (Get $get) => collect(range(
                            1,
                            min((int) ($get('tariff.tier_count') ?? 0), self::MAX_RENDERED_TIERS)
                        ))->map(
                            fn (int $day) => TextInput::make("tariff_tiers.{$day}")
                                ->label("День {$day}")
                                ->numeric()
                                ->minValue(0)
                        )->all()
                    )
                    ->columns(4),
            ]);
    }

    /**
     * @return array<int, Component>
     */
    protected static function translationFieldset(string $locale): array
    {
        return [
            TextInput::make("translations.{$locale}.name")
                ->label('Назва')
                ->rule("required_with:translations.{$locale}.summary,translations.{$locale}.description,translations.{$locale}.extra_info,translations.{$locale}.seo_title,translations.{$locale}.seo_description")
                ->maxLength(255),
            Textarea::make("translations.{$locale}.summary")
                ->label('Анонс'),
            Textarea::make("translations.{$locale}.description")
                ->label('Опис'),
            Textarea::make("translations.{$locale}.extra_info")
                ->label('Прокатна довідка')
                ->helperText('Комплектація, характеристики, умови видачі'),
            TextInput::make("translations.{$locale}.seo_title")
                ->label('SEO-заголовок')
                ->maxLength(255),
            Textarea::make("translations.{$locale}.seo_description")
                ->label('SEO-опис'),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['translations', 'category.translations']))
            ->columns([
                TextColumn::make('name')
                    ->label('Назва')
                    ->state(fn (RentalProduct $record) => $record->translations->firstWhere('locale', 'ru')?->name
                        ?? $record->translations->firstWhere('locale', 'uk')?->name)
                    ->searchable(
                        query: fn (Builder $query, string $search) => $query->whereHas(
                            'translations',
                            fn (Builder $q) => $q->where('name', 'like', "%{$search}%")
                        ),
                    ),
                TextColumn::make('slug')
                    ->label('Slug')
                    ->searchable(),
                TextColumn::make('status')
                    ->label('Статус')
                    ->badge(),
                TextColumn::make('category.id')
                    ->label('Категорія')
                    ->state(fn (RentalProduct $record) => $record->category ? RentalCategoryResource::categoryLabel($record->category) : null)
                    ->placeholder('— без категорії —'),
                IconColumn::make('has_uk_translation')
                    ->label('UK')
                    ->state(fn (RentalProduct $record) => (bool) $record->translations->firstWhere('locale', 'uk'))
                    ->boolean(),
                TextColumn::make('used_price')
                    ->label('Ціна б/в')
                    ->money('UAH')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('article')
                    ->label('Артикул')
                    ->searchable(),
                TextColumn::make('legacy_id')
                    ->label('ID у легасі')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Створено')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Оновлено')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Статус')
                    ->options([
                        'enabled' => 'Увімкнено',
                        'disabled' => 'Вимкнено',
                    ]),
                SelectFilter::make('rental_category_id')
                    ->label('Категорія')
                    ->options(
                        fn () => RentalCategory::query()
                            ->with('translations')
                            ->get()
                            ->mapWithKeys(fn (RentalCategory $category) => [
                                $category->id => RentalCategoryResource::categoryLabel($category),
                            ])
                    ),
                // Not decoration: this is the screen that shows what is left
                // to translate (card task item 4).
                TernaryFilter::make('has_uk_translation')
                    ->label('Українська версія')
                    ->placeholder('Будь-які')
                    ->trueLabel('Є українська версія')
                    ->falseLabel('Немає української версії')
                    ->queries(
                        true: fn (Builder $query) => $query->whereHas('translations', fn (Builder $q) => $q->where('locale', 'uk')),
                        false: fn (Builder $query) => $query->whereDoesntHave('translations', fn (Builder $q) => $q->where('locale', 'uk')),
                    ),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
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
            'index' => ListRentalProducts::route('/'),
            'create' => CreateRentalProduct::route('/create'),
            'edit' => EditRentalProduct::route('/{record}/edit'),
        ];
    }
}
