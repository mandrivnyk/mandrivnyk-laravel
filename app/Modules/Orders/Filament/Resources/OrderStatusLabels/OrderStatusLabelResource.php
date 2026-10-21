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

    protected static ?string $navigationLabel = 'Статуси замовлень';

    /** P-153: the setup group of the menu; the address and the access are unchanged. */
    protected static string|\UnitEnum|null $navigationGroup = 'Наладка';

    protected static ?int $navigationSort = 893;

    protected static ?string $modelLabel = 'статус замовлення';

    protected static ?string $pluralModelLabel = 'статуси замовлень';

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
                ->label('Код (змінити не можна)')
                ->helperText('Код тримає правила: силу щабля, зайнятість одиниці, зіставлення з бронюванням.')
                ->disabled()
                ->dehydrated(false),
            TextInput::make('name_uk')->label('Назва українською')->maxLength(255)
                ->helperText('Порожня — покажеться код.'),
            TextInput::make('name_ru')->label('Назва російською')->maxLength(255)
                ->helperText('Порожня — покажеться код.'),
            Select::make('color')->label('Колір')->options(OrderStatusLabels::COLORS)->native(false),
            Select::make('icon')->label('Іконка')->options(OrderStatusLabels::ICONS)->native(false),
            TextInput::make('sort_order')->label('Порядок')->numeric()->integer()->minValue(0)->maxValue(65535)->required()
                ->helperText('Лише для ока: порядок кнопок і списків. Нічого не дозволяє й не забороняє.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('code')->label('Код'),
                TextColumn::make('name_uk')->label('Українською')->toggleable(),
                TextColumn::make('name_ru')->label('Російською')->toggleable(),
                TextColumn::make('color')->label('Колір')->toggleable(),
                TextColumn::make('icon')->label('Іконка')->toggleable(),
                TextColumn::make('sort_order')->label('Порядок')->sortable()->toggleable(),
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
