<?php

namespace App\Modules\Orders\Filament\Resources\OrderStatusLabels;

use App\Filament\Resources\SentenceCaseResource;
use App\Modules\Orders\Exceptions\OrderStatusesAreFixed;
use App\Modules\Orders\Filament\Resources\OrderStatusLabels\Pages\EditOrderStatusLabel;
use App\Modules\Orders\Filament\Resources\OrderStatusLabels\Pages\ListOrderStatusLabels;
use App\Modules\Orders\Labels\OrderStatusLabels;
use App\Modules\Orders\Models\OrderStatusLabel;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/tasks/P-91-editable-statuses.md: captions of the seven order statuses.
 * Edit only: no create page, no delete, and the code is shown, never edited.
 * What the screen says about it is {@see OrderStatusesAreFixed::MESSAGE}.
 */
class OrderStatusLabelResource extends SentenceCaseResource
{
    protected static ?string $model = OrderStatusLabel::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Статуси замовлень');
    }

    /** P-153: the setup group of the menu; the address and the access are unchanged. */
    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('Наладка');
    }

    protected static ?int $navigationSort = 893;

    public static function getModelLabel(): string
    {
        return __('статус замовлення');
    }

    public static function getPluralModelLabel(): string
    {
        return __('статуси замовлень');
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

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('code')
                ->label(fn () => __('Код (змінити не можна)'))
                ->helperText(__('Код тримає правила: силу щабля, зайнятість одиниці, зіставлення з бронюванням.'))
                ->disabled()
                ->dehydrated(false),
            TextInput::make('name_uk')->label(fn () => __('Назва українською'))->maxLength(255)
                ->helperText(__('Порожня — покажеться код.')),
            TextInput::make('name_ru')->label(fn () => __('Назва російською'))->maxLength(255)
                ->helperText(__('Порожня — покажеться код.')),
            Select::make('color')->label(fn () => __('Колір'))->options(array_map(fn (string $w): string => __($w), OrderStatusLabels::COLORS))->native(false),
            Select::make('icon')->label(fn () => __('Іконка'))->options(array_map(fn (string $w): string => __($w), OrderStatusLabels::ICONS))->native(false),
            TextInput::make('sort_order')->label(fn () => __('Порядок'))->numeric()->integer()->minValue(0)->maxValue(65535)->required()
                ->helperText(__('Лише для ока: порядок кнопок і списків. Нічого не дозволяє й не забороняє.')),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('code')->label(fn () => __('Код')),
                TextColumn::make('name_uk')->label(fn () => __('Українською'))->toggleable(),
                TextColumn::make('name_ru')->label(fn () => __('Російською'))->toggleable(),
                TextColumn::make('color')->label(fn () => __('Колір'))->toggleable(),
                TextColumn::make('icon')->label(fn () => __('Іконка'))->toggleable(),
                TextColumn::make('sort_order')->label(fn () => __('Порядок'))->sortable()->toggleable(),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrderStatusLabels::route('/'),
            'edit' => EditOrderStatusLabel::route('/{record}/edit'),
        ];
    }
}
