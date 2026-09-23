<?php

namespace App\Modules\Rental\Filament\Resources\RentalCategories;

use App\Modules\Rental\Filament\Resources\RentalCategories\Pages\CreateRentalCategory;
use App\Modules\Rental\Filament\Resources\RentalCategories\Pages\EditRentalCategory;
use App\Modules\Rental\Filament\Resources\RentalCategories\Pages\ListRentalCategories;
use App\Modules\Rental\Models\RentalCategory;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class RentalCategoryResource extends Resource
{
    protected static ?string $model = RentalCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?string $navigationLabel = 'Категорії';

    protected static ?string $modelLabel = 'категорія';

    protected static ?string $pluralModelLabel = 'категорії';

    /**
     * docs/architecture/rental-schema.md, "Каталог": tree via `parent_id`
     * (nullable — a root has no parent), `sort`, `is_active`, and a
     * translations pair with the same `(entity_id, locale)` shape as
     * products (ADR 0009). No pricing or availability fields here — those
     * belong to `rental_products`/`rental_tariffs`, out of this card's scope.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Основне')
                    ->schema([
                        Select::make('parent_id')
                            ->label('Батьківська категорія')
                            ->options(
                                fn (?RentalCategory $record) => RentalCategory::query()
                                    ->when($record, fn (Builder $query) => $query->whereKeyNot($record->id))
                                    ->with('translations')
                                    ->get()
                                    ->mapWithKeys(fn (RentalCategory $category) => [
                                        $category->id => static::categoryLabel($category),
                                    ])
                            )
                            ->searchable()
                            ->native(false),
                        TextInput::make('sort')
                            ->label('Порядок сортування')
                            ->required()
                            ->numeric()
                            ->default(0),
                        Toggle::make('is_active')
                            ->label('Активна')
                            ->default(true),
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
                            ->badge(fn (?RentalCategory $record) => ($record && ! $record->translations->firstWhere('locale', 'uk')) ? 'немає' : null)
                            ->badgeColor('warning')
                            ->schema(static::translationFieldset('uk')),
                        Tab::make('ru')
                            ->label('Русский')
                            ->badge(fn (?RentalCategory $record) => ($record && ! $record->translations->firstWhere('locale', 'ru')) ? 'немає' : null)
                            ->badgeColor('warning')
                            ->schema(static::translationFieldset('ru')),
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
                ->label('Назва')
                ->rule("required_with:translations.{$locale}.summary,translations.{$locale}.description,translations.{$locale}.seo_title,translations.{$locale}.seo_description")
                ->maxLength(255),
            Textarea::make("translations.{$locale}.summary")
                ->label('Анонс'),
            Textarea::make("translations.{$locale}.description")
                ->label('Опис'),
            TextInput::make("translations.{$locale}.seo_title")
                ->label('SEO-заголовок')
                ->maxLength(255),
            Textarea::make("translations.{$locale}.seo_description")
                ->label('SEO-опис'),
        ];
    }

    public static function categoryLabel(RentalCategory $category): string
    {
        $name = $category->translations->firstWhere('locale', 'ru')?->name
            ?? $category->translations->firstWhere('locale', 'uk')?->name;

        return $name ?? "#{$category->id}";
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['parent.translations', 'translations']))
            ->columns([
                TextColumn::make('name')
                    ->label('Назва')
                    ->state(fn (RentalCategory $record) => static::categoryLabel($record))
                    ->searchable(
                        query: fn (Builder $query, string $search) => $query->whereHas(
                            'translations',
                            fn (Builder $q) => $q->where('name', 'like', "%{$search}%")
                        ),
                    ),
                TextColumn::make('parent.id')
                    ->label('Батьківська категорія')
                    ->state(fn (RentalCategory $record) => $record->parent ? static::categoryLabel($record->parent) : null)
                    ->placeholder('— корінь —'),
                TextColumn::make('sort')
                    ->label('Сортування')
                    ->numeric()
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label('Активна')
                    ->boolean(),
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
                //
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
            'index' => ListRentalCategories::route('/'),
            'create' => CreateRentalCategory::route('/create'),
            'edit' => EditRentalCategory::route('/{record}/edit'),
        ];
    }
}
