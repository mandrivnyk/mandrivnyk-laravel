<?php

namespace App\Modules\Rental\Filament\Resources\BoardGroups;

use App\Access\PowerLayout;
use App\Filament\Resources\SentenceCaseResource;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\BoardModelOrder;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\CreateBoardGroup;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\EditBoardGroup;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\ListBoardGroups;
use App\Modules\Rental\Models\BoardGroup;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use App\Support\LocalizedName;
use BackedEnum;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * P-109 (docs/tasks/P-109-board-tabs.md): where the owner declares the tabs of the occupancy board.
 * One form is one group: a name and the categories it gathers, so "Намети" from five categories is
 * one submit, not five edits. A category already in another group is not offered, and the database
 * refuses it anyway (UNIQUE). "Все інше" is not declared here: the board derives it.
 * P-111: the order of the tabs is set by dragging the rows (the table's reorder mode), not typed: `sort` is
 * not a field. Dragging moves a row among rows and touches no category, so a category cannot change group
 * that way; the `models` page orders the models inside a tab the same way.
 * A group is a view of the board; nothing here touches the category tree or a product.
 */
class BoardGroupResource extends SentenceCaseResource
{
    protected static ?string $model = BoardGroup::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Вкладки дошки');
    }

    /** P-153: the setup group of the menu; the address and the access are unchanged. */
    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('Наладка');
    }

    protected static ?int $navigationSort = 892;

    public static function getModelLabel(): string
    {
        return __('вкладку дошки');
    }

    public static function getPluralModelLabel(): string
    {
        return __('вкладки дошки');
    }

    public static function canAccess(): bool
    {
        return PowerLayout::opens(auth()->user(), self::class);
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
        $label = fn ($c) => LocalizedName::of($names[$c->id] ?? collect()) ?? "#{$c->id}";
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

    /**
     * P-111: the tabs as the board shows them, `key => name`: the declared groups in their order and "Все інше"
     * last. The last one is appended here and is not a row, so it can never be dragged.
     *
     * @return array<string, string>
     */
    public static function tabOptions(): array
    {
        $tabs = BoardGroup::query()->orderBy('sort')->orderBy('id')->pluck('name', 'id')->mapWithKeys(fn ($name, $id) => [(string) $id => $name])->all();

        return $tabs + [OccupancyGrid::OTHER => __('Все інше')];
    }

    /**
     * P-111: narrows a products query to the models of one tab; "Все інше" is the products no group reaches.
     * P-115: a group reaches the subtree of its categories, the nearest declared ancestor winning, the same rule
     * the board uses (`OccupancyGrid::nearestDeclared`), so this screen lists exactly the models the tab shows.
     */
    public static function scopeToTab(Builder $query, string $tab): Builder
    {
        $categories = CatalogueCategory::query()->get(['id', 'parent_id']);
        $declared = DB::table('board_group_categories')->pluck('board_group_id', 'catalogue_category_id')->map(fn ($g) => (string) $g)->all();
        $reached = OccupancyGrid::nearestDeclared($categories, $declared);

        if ($tab === OccupancyGrid::OTHER) {
            return $query->where(fn (Builder $q) => $q->whereNull('catalogue_category_id')
                ->orWhereNotIn('catalogue_category_id', array_keys($reached)));
        }

        return $query->whereIn('catalogue_category_id', array_keys(array_filter($reached, fn (string $group) => $group === (string) (int) $tab)));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(fn () => __('Назва вкладки'))->required()->maxLength(64),
            Select::make('categories')->label(fn () => __('Категорії'))
                ->relationship('categories', 'id')
                ->multiple()
                ->options(fn (?BoardGroup $record) => static::freeCategories($record?->id))
                ->helperText(__('Категорія може бути лише в одній вкладці. Вкладка бере й усі підкатегорії обраної категорії; якщо підкатегорія обрана в іншій вкладці, її товари йдуть туди. Товар від цього не змінює категорії.'))
                ->optionsLimit(500)
                ->extraFieldWrapperAttributes(['class' => 'rental-board-group-categories'])
                ->rules([fn (?BoardGroup $record) => function (string $attribute, mixed $value, \Closure $fail) use ($record): void {
                    $taken = array_diff(array_map('intval', (array) $value), array_keys(static::freeCategories($record?->id)));
                    if ($taken !== []) {
                        $fail(__('Категорія вже належить іншій вкладці.'));
                    }
                }]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->reorderable('sort')
            ->columns([
                TextColumn::make('name')->label(fn () => __('Назва')),
                TextColumn::make('categories_count')->counts('categories')->label(fn () => __('Категорій'))->toggleable(),
            ])
            ->recordActions([EditAction::make()])
            ->toolbarActions([DeleteBulkAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBoardGroups::route('/'),
            'models' => BoardModelOrder::route('/models'),
            'create' => CreateBoardGroup::route('/create'),
            'edit' => EditBoardGroup::route('/{record}/edit'),
        ];
    }
}
