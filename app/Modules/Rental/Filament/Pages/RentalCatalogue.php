<?php

namespace App\Modules\Rental\Filament\Pages;

use App\Modules\Rental\Catalogue\CategoryMembership;
use App\Modules\Rental\Catalogue\CategoryNode;
use App\Modules\Rental\Catalogue\CategoryTree;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use BackedEnum;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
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
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;

/**
 * docs/tasks/P-06-rental-catalogue-page.md: the category tree on the left,
 * the product list of the selected branch on the right. The tree query
 * lives in `App\Modules\Rental\Catalogue\CategoryTree`, not here — this
 * class only wires Livewire/Filament state (the selected category, the
 * "з підкатегоріями" toggle, both in the query string) to it.
 *
 * docs/tasks/P-09-catalogue-bulk-actions.md added the two mass actions
 * ("Додати в категорію", "Прибрати з цієї категорії" — logic lives in
 * `App\Modules\Rental\Catalogue\CategoryMembership`, this class only turns
 * its result into a notification) and manual drag ordering. Ordering reuses
 * Filament's own `reorderable()`: when exactly one category is selected and
 * "з підкатегоріями" is off, the table's query is swapped for that
 * category's `products()` relationship (`BelongsToMany`, pivot
 * `catalogue_category_product`), which is the one case Filament's built-in
 * reorder handler writes to a pivot column instead of the model's own table
 * (see `Filament\Tables\Concerns\CanReorderRecords::reorderTable()` in
 * `vendor/filament/tables`). No custom drag handler was needed — see the
 * port report for the API trail that established this.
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

    /**
     * docs/tasks/P-11-catalogue-polish.md, item 1: roots are always expanded
     * (eight of them on the real data); a selected category's ancestors are
     * expanded too, so following a link never lands the selection inside a
     * collapsed branch. Everything else starts collapsed. Built entirely
     * from the already-fetched `$this->tree()` — `CategoryTree::pathIds()`
     * walks the in-memory tree, no query of its own (see
     * `test_the_number_of_queries_to_render_the_page_does_not_depend_on_category_count`
     * in the port report).
     *
     * @return list<int>
     */
    protected function expandedCategoryIds(): array
    {
        $rootIds = array_map(
            fn (CategoryNode $root): int => $root->category->id,
            $this->tree()
        );

        if ($this->categoryId === null) {
            return $rootIds;
        }

        return array_values(array_unique([
            ...$rootIds,
            ...CategoryTree::pathIds($this->tree(), $this->categoryId),
        ]));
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

    /**
     * Card item 3: manual order only makes sense for exactly one category's
     * own `sort` column — with "з підкатегоріями" on, or with no category
     * selected, the list mixes rows that each have their own `sort` in
     * their own category, and there is no single order to drag into.
     */
    protected function canReorder(): bool
    {
        return $this->categoryId !== null
            && ! $this->includeDescendants
            && $this->selectedNode() !== null;
    }

    /**
     * The explanation Webasyst showed in this exact spot instead of quietly
     * disabling drag (card's "не мовчки"). `null` when reordering is
     * available — the view renders the opposite, positive message then.
     */
    protected function reorderUnavailableReason(): ?string
    {
        if ($this->canReorder()) {
            return null;
        }

        if ($this->categoryId === null || $this->selectedNode() === null) {
            return 'спершу виберіть одну категорію в дереві ліворуч';
        }

        return 'вимкніть перемикач «включно з підкатегоріями» — інакше в списку товари з різних категорій, і спільного порядку немає';
    }

    /**
     * Same fallback chain as the "name" column (ru, then uk) — used for the
     * skipped-product names in the "Прибрати з цієї категорії" notification,
     * so the message names the same thing the row itself would show.
     */
    protected function productDisplayName(CatalogueProduct $product): string
    {
        return $product->translations->firstWhere('locale', 'ru')?->name
            ?? $product->translations->firstWhere('locale', 'uk')?->name
            ?? "#{$product->id}";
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
                                'expandedCategoryIds' => $this->expandedCategoryIds(),
                            ])
                            ->columnSpan(1),
                        Group::make([
                            View::make('filament.rental.catalogue.reorder-hint')
                                ->viewData(fn (): array => [
                                    'reorderable' => $this->canReorder(),
                                    'reason' => $this->reorderUnavailableReason(),
                                ]),
                            EmbeddedTable::make(),
                        ])->columnSpan(3),
                    ]),
            ]);
    }

    /**
     * Columns copied from `CatalogueProductResource::table()` (card item 5:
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
            // docs/tasks/P-09: `->query()` wins over `->relationship()`
            // whenever it returns non-null (`HasQuery::getQuery()`), so
            // these two are mutually exclusive by construction — exactly
            // one of them is non-null for any given render. The
            // relationship branch is what makes `reorderable('sort', ...)`
            // below write to the pivot instead of `catalogue_products`; see
            // the class docblock and the port report.
            ->query(fn (): ?Builder => $this->canReorder() ? null : $this->productsQuery())
            ->relationship(fn (): ?BelongsToMany => $this->canReorder()
                ? $this->selectedNode()->category->products()->with(['translations', 'category.translations', 'variants'])
                : null)
            ->reorderable('sort', fn (): bool => $this->canReorder())
            // docs/tasks/P-11-catalogue-polish.md item 2: this is a catalogue
            // browsing screen (201 products on the real data — 21 pages at
            // Filament's own default of 10), not an events feed. `10` is
            // dropped from the option list entirely, so the default falls
            // through to `Arr::first($options)` (`getDefaultPaginationPageOption()`
            // in `vendor/filament/tables/src/Table/Concerns/CanPaginateRecords.php`)
            // — spelled out explicitly here anyway so the default does not
            // depend on that fallback surviving a future Filament upgrade.
            ->paginationPageOptions([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->columns([
                TextColumn::make('name')
                    ->label('Назва')
                    ->state(fn (CatalogueProduct $record) => $this->productDisplayName($record)),
                TextColumn::make('article')
                    ->label('Артикул'),
                TextColumn::make('status')
                    ->label('Статус')
                    ->badge(),
                IconColumn::make('has_uk_translation')
                    ->label('UK')
                    ->state(fn (CatalogueProduct $record) => (bool) $record->translations->firstWhere('locale', 'uk'))
                    ->boolean(),
                TextColumn::make('price')
                    ->label('Ціна')
                    ->money('UAH')
                    ->placeholder('— немає варіантів або в б/в-варіанта немає ціни —')
                    // P-37, ADR 0023: the price the storefront shows. Sorting
                    // repeats the accessor's rule in one subquery, not MIN().
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                        CatalogueProduct::priceSortSubquery(),
                        $direction,
                    )),
                TextColumn::make('used_price')
                    ->label('Ціна б/в')
                    ->money('UAH')
                    ->placeholder('— немає б/в-варіанта або в нього немає ціни —')
                    // P-15: `used_price` is derived (CatalogueProduct::usedPrice()),
                    // not a column — sorting goes through the same
                    // MIN(price) subquery the accessor computes in PHP,
                    // same as CatalogueProductResource::table() — see that
                    // method's comment (P-36/ADR 0023) for why this still
                    // matches the accessor and where it does not.
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                        CatalogueProductVariant::query()
                            ->selectRaw('MIN(price)')
                            ->whereColumn('catalogue_product_variants.catalogue_product_id', 'catalogue_products.id')
                            ->where('condition', VariantCondition::Used->value),
                        $direction,
                    )),
                TextColumn::make('slug')
                    ->label('Slug')
                    ->limit(30)
                    ->tooltip(fn (CatalogueProduct $record): string => $record->slug)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('legacy_id')
                    ->label('ID у легасі')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordUrl(fn (CatalogueProduct $record): string => CatalogueProductResource::getUrl('edit', ['record' => $record]))
            ->toolbarActions([
                BulkActionGroup::make([
                    $this->addToCategoryBulkAction(),
                    $this->removeFromCategoryBulkAction(),
                ]),
            ]);
    }

    /**
     * P-09, "Додати в категорію". Always available — unlike removal, this
     * one is not scoped to the tree's current selection, since it never
     * risks the ADR 0016 invariant (see `CategoryMembership::add()`).
     */
    protected function addToCategoryBulkAction(): BulkAction
    {
        return BulkAction::make('addToCategory')
            ->label('Додати в категорію')
            ->icon(Heroicon::OutlinedFolderPlus)
            ->schema([
                Select::make('categoryId')
                    ->label('Категорія')
                    ->options(
                        fn () => CatalogueCategory::query()
                            ->with('translations')
                            ->orderBy('sort')
                            ->orderBy('id')
                            ->get()
                            ->mapWithKeys(fn (CatalogueCategory $category) => [
                                $category->id => CatalogueCategoryResource::categoryLabel($category),
                            ])
                    )
                    ->searchable()
                    ->native(false)
                    ->required(),
            ])
            ->action(function (array $data, EloquentCollection $records): void {
                $category = CatalogueCategory::findOrFail($data['categoryId']);

                $result = CategoryMembership::add($category, $records->pluck('id'));

                Notification::make()
                    ->title('Додано в категорію')
                    ->body("Додано: {$result->added}. Уже було в категорії: {$result->alreadyPresent}.")
                    ->success()
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * P-09, "Прибрати з цієї категорії". Only makes sense once a category
     * is selected in the tree — there is no "this category" otherwise.
     *
     * docs/tasks/P-11-catalogue-polish.md item 3: found on `P-09` review —
     * with "включно з підкатегоріями" on (the default, `P-06`), the visible
     * list can contain products that have no pivot row for the *selected*
     * category at all (they are shown only because they lie in a
     * descendant). The action still works `detach()`-only against the
     * selected category, never the subtree (see `CategoryMembership::remove()`'s
     * own docblock and the "чого не робимо" in the card), so those products
     * were previously removed silently — zero rows affected, nothing said.
     * The notification names that third bucket.
     *
     * It does NOT disable itself when the whole selection is that bucket,
     * although P-11 asked for exactly that. Filament does not hand the live
     * selection to a bulk action's `disabled()` closure while the table is
     * being rendered: `$records` arrives empty, so the guard read "nothing
     * selected belongs here" for every selection and the action was dead in
     * every state, including the correct one (found in the browser
     * 2026-09-25, subcategories off, a real category selected, two of its
     * products ticked). The three-bucket message already says what happened,
     * which is what the guard was protecting against.
     */
    protected function removeFromCategoryBulkAction(): BulkAction
    {
        return BulkAction::make('removeFromCategory')
            ->label('Прибрати з цієї категорії')
            ->icon(Heroicon::OutlinedFolderMinus)
            ->color('danger')
            ->visible(fn (): bool => $this->selectedNode() !== null)
            ->tooltip(fn (): ?string => $this->includeDescendants
                ? 'Прибирає лише з вибраної категорії, не з підкатегорій. Товари, що лежать глибше, будуть пропущені — скільки саме, скаже повідомлення.'
                : null)
            ->requiresConfirmation()
            ->action(function (EloquentCollection $records): void {
                $category = $this->selectedNode()?->category;

                if ($category === null) {
                    // Unreachable through the UI (the action is hidden),
                    // but the tree can go stale mid-session — see
                    // `productsQuery()`'s own comment on the same case.
                    return;
                }

                $result = CategoryMembership::remove($category, $records);

                $message = "Прибрано: {$result->removed}. Пропущено (канонічна категорія товару): {$result->skippedCount()}."
                    ." Не належать цій категорії: {$result->notBelongingCount()}.";

                if ($result->skipped !== []) {
                    $names = collect($result->skipped)
                        ->map(fn (CatalogueProduct $product) => $this->productDisplayName($product))
                        ->implode(', ');

                    $message .= " Пропущені товари: {$names}. Змінити канонічну категорію можна у формі товару.";
                }

                Notification::make()
                    ->title('Прибрано з категорії')
                    ->body($message)
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * "прив'язаного саме до цієї категорії" (card item 3) — a pivot row in
     * `catalogue_category_product` for the selected category's own id, not the
     * subtree. True for both an ordinary member (would be removed) and a
     * product for which this category is canonical (would be skipped) —
     * either way the product does belong here, so the action stays enabled;
     * only the "not in this category at all" bucket disables it.
     */
    protected function noneOfTheSelectionBelongsToTheSelectedCategory(EloquentCollection $records): bool
    {
        $category = $this->selectedNode()?->category;

        if ($category === null || $records->isEmpty()) {
            return true;
        }

        return ! DB::table('catalogue_category_product')
            ->where('catalogue_category_id', $category->id)
            ->whereIn('catalogue_product_id', $records->pluck('id'))
            ->exists();
    }

    protected function productsQuery(): Builder
    {
        // `variants` eager-loaded for the same reason as
        // CatalogueProductResource::table(): `article`/`used_price` are
        // accessors derived from it (P-15, rule updated by P-36/ADR 0023),
        // and this query backs the list that P-15's constant-query-count
        // test exercises.
        $query = CatalogueProduct::query()->with(['translations', 'category.translations', 'variants']);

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
            fn (Builder $categories) => $categories->whereIn('catalogue_categories.id', $categoryIds)
        );
    }
}
