<?php

namespace App\Modules\Rental\Filament\Pages;

use App\Modules\Rental\Catalogue\CategoryNode;
use App\Modules\Rental\Catalogue\CategoryTree;
use App\Modules\Rental\Filament\Resources\RentalProducts\RentalProductResource;
use App\Modules\Rental\Models\RentalProduct;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

/**
 * docs/tasks/P-06-rental-catalogue-page.md: the category tree on the left,
 * the product list of the selected branch on the right. The tree query
 * lives in `App\Modules\Rental\Catalogue\CategoryTree`, not here — this
 * class only wires Livewire/Filament state (the selected category, the
 * "з підкатегоріями" toggle, both in the query string) to it.
 *
 * No mass actions, no drag-and-drop (card's "Межі") — the row simply links
 * to `RentalProductResource`'s own edit page, which is untouched.
 */
class RentalCatalogue extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?string $navigationLabel = 'Каталог';

    protected static ?string $title = 'Каталог прокату';

    /**
     * docs/tasks/P-08-catalogue-layout.md item 1: this page, and only this
     * page, uses the full width of the window — the panel's own default
     * (`filament()->getMaxContentWidth()`, ~7xl) still applies everywhere
     * else, because forms and the rest of the admin read better narrow.
     */
    protected Width|string|null $maxContentWidth = Width::Full;

    /**
     * Kept nullable rather than defaulted to a root id: "без вибраної —
     * усі товари" is itself a valid, and the initial, state (card item 5).
     */
    #[Url(as: 'category', except: null)]
    public ?int $categoryId = null;

    /**
     * Card item 5: on by default, because six of the eight catalogue roots
     * have zero *own* products — without this, a freshly opened root would
     * look empty even though its subtree is not.
     */
    #[Url(as: 'subcategories', except: true)]
    public bool $includeDescendants = true;

    /**
     * @var list<CategoryNode>|null
     */
    private ?array $treeCache = null;

    /**
     * @return list<CategoryNode>
     */
    protected function tree(): array
    {
        return $this->treeCache ??= CategoryTree::build();
    }

    protected function selectedNode(): ?CategoryNode
    {
        if ($this->categoryId === null) {
            return null;
        }

        return CategoryTree::find($this->tree(), $this->categoryId);
    }

    public function selectCategory(?int $categoryId): void
    {
        $this->categoryId = $categoryId;
        $this->resetPage();
    }

    public function resetCategory(): void
    {
        $this->selectCategory(null);
    }

    public function updatedIncludeDescendants(): void
    {
        $this->resetPage();
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(['default' => 1, 'lg' => 4])
                    ->schema([
                        View::make('filament.rental.catalogue.tree')
                            ->viewData(fn (): array => [
                                'roots' => $this->tree(),
                                'selectedCategoryId' => $this->categoryId,
                            ])
                            ->columnSpan(1),
                        EmbeddedTable::make()
                            ->columnSpan(3),
                    ]),
            ]);
    }

    /**
     * Columns copied from `RentalProductResource::table()` (card item 5:
     * "колонки бери звідти, не вигадуй нові"). Not extracted into a shared
     * method — the card explicitly forbids touching that resource, and a
     * shared static helper would count as touching it.
     *
     * docs/tasks/P-08-catalogue-layout.md item 2: default-visible columns
     * are Назва, Артикул, Статус, UK, Ціна б/в — that order, per the card.
     * `slug` and `legacy_id` are the least useful while browsing and the
     * most space-hungry (`slug` up to 63 chars), so they move behind the
     * column toggle instead of being shown and truncated by default.
     */
    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->productsQuery())
            ->columns([
                TextColumn::make('name')
                    ->label('Назва')
                    ->state(fn (RentalProduct $record) => $record->translations->firstWhere('locale', 'ru')?->name
                        ?? $record->translations->firstWhere('locale', 'uk')?->name),
                TextColumn::make('article')
                    ->label('Артикул'),
                TextColumn::make('status')
                    ->label('Статус')
                    ->badge(),
                IconColumn::make('has_uk_translation')
                    ->label('UK')
                    ->state(fn (RentalProduct $record) => (bool) $record->translations->firstWhere('locale', 'uk'))
                    ->boolean(),
                TextColumn::make('used_price')
                    ->label('Ціна б/в')
                    ->money('UAH')
                    ->sortable(),
                TextColumn::make('slug')
                    ->label('Slug')
                    ->limit(30)
                    ->tooltip(fn (RentalProduct $record): string => $record->slug)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('legacy_id')
                    ->label('ID у легасі')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordUrl(fn (RentalProduct $record): string => RentalProductResource::getUrl('edit', ['record' => $record]));
    }

    protected function productsQuery(): Builder
    {
        $query = RentalProduct::query()->with(['translations', 'category.translations']);

        if ($this->categoryId === null) {
            return $query;
        }

        $node = $this->selectedNode();

        // The id in the query string does not resolve to a category
        // (deleted, or hand-edited) — fall back to "no filter" rather than
        // erroring; this state is reachable simply by editing the URL.
        if ($node === null) {
            return $query;
        }

        $categoryIds = $this->includeDescendants
            ? $node->categoryIdsInSubtree()
            : [$node->category->id];

        return $query->whereHas(
            'categories',
            fn (Builder $categories) => $categories->whereIn('rental_categories.id', $categoryIds)
        );
    }
}
