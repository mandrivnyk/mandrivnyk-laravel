<?php

namespace App\Modules\Rental\Filament\Resources\BoardMarks;

use App\Access\PowerLayout;
use App\Filament\Resources\SentenceCaseResource;
use App\Modules\Rental\Filament\Resources\BoardMarks\Pages\EditBoardMark;
use App\Modules\Rental\Filament\Resources\BoardMarks\Pages\ListBoardMarks;
use App\Modules\Rental\Models\BoardMark;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/tasks/P-178-board-marks-are-editable.md: the four letters of the occupancy board and the
 * words beside them in its legend. Edit only: no create page, no delete, the code is shown and
 * never edited. A letter is required, has no spaces, is at most {@see BoardMark::MAX_LENGTH}
 * characters and is not the letter of another row.
 */
class BoardMarkResource extends SentenceCaseResource
{
    protected static ?string $model = BoardMark::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLanguage;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Позначки дошки');
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('Наладка');
    }

    protected static ?int $navigationSort = 894;

    public static function getModelLabel(): string
    {
        return __('позначку дошки');
    }

    public static function getPluralModelLabel(): string
    {
        return __('позначки дошки');
    }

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

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('code')
                ->label(fn () => __('Код (змінити не можна)'))
                ->helperText(__('Код каже, що позначає буква: початок броні, кінець, усна бронь, закріплена річ.'))
                ->disabled()
                ->dehydrated(false),
            TextInput::make('mark')->label(fn () => __('Буква на дошці'))
                ->required()
                ->maxLength(BoardMark::MAX_LENGTH)
                ->rule('regex:/^\S+$/u')
                ->unique(ignoreRecord: true)
                ->validationMessages([
                    'regex' => __('Буква не може містити пробілів.'),
                    'unique' => __('Така буква вже є в іншої позначки: дошка з двома однаковими буквами нечитна.'),
                ])
                ->helperText(__('До :max знаків: стовпець одиниці вузький, і довша буква не вміститься. Порожньою бути не може.', ['max' => BoardMark::MAX_LENGTH])),
            TextInput::make('name_uk')->label(fn () => __('Пояснення в легенді українською'))->required()->maxLength(255),
            TextInput::make('name_ru')->label(fn () => __('Пояснення в легенді російською'))->maxLength(255)
                ->helperText(__('Порожнє — у російському інтерфейсі покажеться українське.')),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->columns([
                TextColumn::make('code')->label(fn () => __('Код')),
                TextColumn::make('mark')->label(fn () => __('Буква'))->toggleable(),
                TextColumn::make('name_uk')->label(fn () => __('Українською'))->toggleable(),
                TextColumn::make('name_ru')->label(fn () => __('Російською'))->toggleable(),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBoardMarks::route('/'),
            'edit' => EditBoardMark::route('/{record}/edit'),
        ];
    }
}
