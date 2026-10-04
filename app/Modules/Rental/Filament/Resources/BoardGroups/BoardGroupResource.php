<?php

namespace App\Modules\Rental\Filament\Resources\BoardGroups;

use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\CreateBoardGroup;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\EditBoardGroup;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\ListBoardGroups;
use App\Modules\Rental\Models\BoardGroup;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use BackedEnum;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;

/**
 * P-109 (docs/tasks/P-109-board-tabs.md): where the owner declares the tabs of the occupancy board.
 * One form is one group: a name and the categories it gathers, so "Намети" from five categories is
 * one submit, not five edits. A category already in another group is not offered, and the database
 * refuses it anyway (UNIQUE). "Все інше" is not declared here: the board derives it.
 * A group is a view of the board; nothing here touches the category tree or a product.
 */
class BoardGroupResource extends Resource
{
    protected static ?string $model = BoardGroup::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static ?string $navigationLabel = 'Вкладки дошки';

    protected static ?string $modelLabel = 'вкладка дошки';

    protected static ?string $pluralModelLabel = 'вкладки дошки';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasFullAccess();
    }

    /**
     * Categories of no other group (and those of this one), as `id => name`, the tree flattened
     * with children after their parent.
     *
     * @return array<int, string>
     */
    public static function freeCategories(?int $groupId): array
    {
        $taken = DB::table('board_group_categories')->when($groupId !== null, fn ($q) => $q->where('board_group_id', '!=', $groupId))->pluck('catalogue_category_id')->all();
        $categories = CatalogueCategory::query()->orderBy('sort')->orderBy('id')->get(['id', 'parent_id']);
        $names = CatalogueCategoryTranslation::query()->get(['catalogue_category_id', 'locale', 'name'])->groupBy('catalogue_category_id');
        $label = fn ($c) => ($names[$c->id] ?? collect())->firstWhere('locale', 'ru')?->name ?? ($names[$c->id] ?? collect())->firstWhere('locale', 'uk')?->name ?? "#{$c->id}";
        $children = $categories->groupBy(fn ($c) => $c->parent_id ?? 0);
        $out = [];
        $walk = function (int $parent, int $depth) use (&$walk, $children, $taken, $label, &$out): void {
            foreach ($children[$parent] ?? [] as $c) {
                if (isset($out[$c->id])) {
                    continue;
                }
                if (! in_array($c->id, $taken, true)) {
                    $out[$c->id] = str_repeat('— ', $depth).$label($c);
                }
                $walk((int) $c->id, $depth + 1);
            }
        };
        $walk(0, 0);

        return $out;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Назва вкладки')->required()->maxLength(64),
            TextInput::make('sort')->label('Порядок')->numeric()->minValue(0)->maxValue(65535)->default(0)->required()
                ->helperText('Менше число — вкладка лівіше. «Все інше» завжди остання.'),
            Select::make('categories')->label('Категорії')
                ->relationship('categories', 'id')
                ->multiple()
                ->options(fn (?BoardGroup $record) => static::freeCategories($record?->id))
                ->helperText('Категорія може бути лише в одній вкладці. Підкатегорії треба обирати окремо. Товар від цього не змінює категорії.')
                ->rules([fn (?BoardGroup $record) => function (string $attribute, mixed $value, \Closure $fail) use ($record): void {
                    $taken = array_diff(array_map('intval', (array) $value), array_keys(static::freeCategories($record?->id)));
                    if ($taken !== []) {
                        $fail('Категорія вже належить іншій вкладці.');
                    }
                }]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->columns([
                TextColumn::make('name')->label('Назва'),
                TextColumn::make('sort')->label('Порядок')->toggleable(),
                TextColumn::make('categories_count')->counts('categories')->label('Категорій')->toggleable(),
            ])
            ->recordActions([EditAction::make()])
            ->toolbarActions([DeleteBulkAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBoardGroups::route('/'),
            'create' => CreateBoardGroup::route('/create'),
            'edit' => EditBoardGroup::route('/{record}/edit'),
        ];
    }
}
