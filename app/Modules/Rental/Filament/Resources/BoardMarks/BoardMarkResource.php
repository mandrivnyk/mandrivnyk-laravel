<?php

namespace App\Modules\Rental\Filament\Resources\BoardMarks;

use App\Filament\Resources\SentenceCaseResource;
use App\Access\PowerLayout;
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

    protected static ?string $navigationLabel = 'Позначки дошки';

    protected static string|\UnitEnum|null $navigationGroup = 'Наладка';

    protected static ?int $navigationSort = 894;

    protected static ?string $modelLabel = 'позначку дошки';

    protected static ?string $pluralModelLabel = 'позначки дошки';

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
                ->label('Код (змінити не можна)')
                ->helperText('Код каже, що позначає буква: початок броні, кінець, усна бронь, закріплена річ.')
                ->disabled()
                ->dehydrated(false),
            TextInput::make('mark')->label('Буква на дошці')
                ->required()
                ->maxLength(BoardMark::MAX_LENGTH)
                ->rule('regex:/^\S+$/u')
                ->unique(ignoreRecord: true)
                ->validationMessages([
                    'regex' => 'Буква не може містити пробілів.',
                    'unique' => 'Така буква вже є в іншої позначки: дошка з двома однаковими буквами нечитна.',
                ])
                ->helperText('До '.BoardMark::MAX_LENGTH.' знаків: стовпець одиниці вузький, і довша буква не вміститься. Порожньою бути не може.'),
            TextInput::make('name_uk')->label('Пояснення в легенді українською')->required()->maxLength(255),
            TextInput::make('name_ru')->label('Пояснення в легенді російською')->maxLength(255)
                ->helperText('Порожнє — у російському інтерфейсі покажеться українське.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->columns([
                TextColumn::make('code')->label('Код'),
                TextColumn::make('mark')->label('Буква')->toggleable(),
                TextColumn::make('name_uk')->label('Українською')->toggleable(),
                TextColumn::make('name_ru')->label('Російською')->toggleable(),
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
