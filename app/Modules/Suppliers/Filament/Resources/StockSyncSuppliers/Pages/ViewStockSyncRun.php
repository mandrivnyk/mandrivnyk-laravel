<?php

namespace App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages;

use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Suppliers\Catalogue\ProductFromSupplierRow;
use App\Modules\Suppliers\Enums\StockSyncItemStatus;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use App\Modules\Suppliers\Models\StockSyncItem;
use App\Modules\Suppliers\Models\StockSyncRun;
use App\Support\LocalizedName;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;

/**
 * docs/tasks/P-534: one run - its rows with their status and, for the touched ones, «було -> стало» apart for the
 * stock and the price; for a failed run, the text of its error. Reads only: a pair is shown as the table holds it, and
 * a row that changed nothing has no pair, so its cells are empty (not «3 -> 3»).
 *
 * P-658: a ZEROED row has no line in the price list, so the two columns the file fills - the article and the
 * name - were written empty and the screen showed «—» about a row that says «обнулено». Runs made from
 * 05.12 carry the article of our variant and the name of its product in the row itself
 * (SupplierScope::absentToZero), a snapshot like every other row of the log. The fallback below is for the
 * runs made BEFORE that: their rows hold the ids and no words, and resolving the two through the ids costs
 * one eager load and makes the owner's own run #14 readable. It is not the path a new run takes, and a
 * variant deleted since (P-333) leaves the «—» the log honestly has.
 *
 * P-659: and the same row's «Рядок» is «—», not 0. `row_number` is an unsigned column with no null in it,
 * so 0 is the SENTINEL for «this row has no line in the file» - and the sort leans on it, which is how the
 * zeroed rows come first. The 0 therefore stays in the database and goes only in the SHOWING. The column
 * asks the row's STATUS rather than comparing the number with zero: a matched row that somehow carried a 0
 * would be hidden by the second rule and shown, correctly, by the first.
 */
class ViewStockSyncRun extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string $resource = StockSyncSupplierResource::class;

    protected string $view = 'filament.suppliers.run';

    #[Locked]
    public int $runId = 0;

    public function mount(int|string $record): void
    {
        $this->runId = (int) StockSyncRun::findOrFail($record)->id;
    }

    public function run(): StockSyncRun
    {
        return StockSyncRun::with(['supplier', 'user'])->findOrFail($this->runId);
    }

    public function getTitle(): string
    {
        return __('Прогін #:id', ['id' => $this->runId]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')->label(fn () => __('Усі прогони'))->color('gray')
                ->url(StockSyncSupplierResource::getUrl('runs')),
        ];
    }

    /** A value the row really holds, or null for a cell the column shows as «—». */
    private static function words(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * P-658, for rows written before this card: the product's name, ru first and uk after it - the order
     * every other admin screen of the catalogue reads a product by, because the data came from the legacy in
     * Russian and a product with no Ukrainian name is an ordinary state.
     */
    private static function productName(StockSyncItem $item): ?string
    {
        $translations = $item->product?->translations;

        return $translations === null ? null : self::words(LocalizedName::of($translations));
    }

    /** "3 -> 7"; empty when the row did not touch the field. Whole hryvnias, as everywhere on the screens. */
    private static function pair(mixed $from, mixed $to, bool $money): ?string
    {
        if ($from === null && $to === null) {
            return null;
        }
        $show = fn (mixed $value): string => $value === null ? '—' : ($money ? number_format((float) $value, 0, '', ' ') : (string) $value);

        return $show($from).' → '.$show($to);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => StockSyncItem::query()->where('stock_sync_run_id', $this->runId)
                ->with(['variant', 'product.translations']))
            ->defaultSort(fn (Builder $query) => $query->orderBy('row_number')->orderBy('id'))
            ->columns([
                TextColumn::make('row_number')->label(fn () => __('Рядок'))->placeholder('—')->toggleable()
                    ->state(fn (StockSyncItem $item): ?string => $item->status === StockSyncItemStatus::Zeroed
                        ? null
                        : (string) $item->row_number),
                TextColumn::make('status')->label(fn () => __('Стан'))->badge()
                    ->formatStateUsing(fn (StockSyncItemStatus $state): string => match ($state) {
                        StockSyncItemStatus::Matched => __('Зіставлено'),
                        StockSyncItemStatus::Unmatched => __('Немає в каталозі'),
                        StockSyncItemStatus::Ambiguous => __('Неоднозначно'),
                        StockSyncItemStatus::Invalid => __('Непридатний'),
                        StockSyncItemStatus::Zeroed => __('Обнулено'),
                    }),
                TextColumn::make('vendor_code')->label(fn () => __('Артикул'))->placeholder('—')->toggleable()
                    ->state(fn (StockSyncItem $item): ?string => self::words($item->vendor_code) ?? self::words($item->variant?->article)),
                TextColumn::make('name')->label(fn () => __('Назва'))->placeholder('—')->toggleable()
                    ->state(fn (StockSyncItem $item): ?string => self::words($item->name) ?? self::productName($item)),
                TextColumn::make('stock_change')->label(fn () => __('Залишок: було → стало'))->toggleable()
                    ->state(fn (StockSyncItem $item): ?string => self::pair($item->stock_from, $item->stock_to, false)),
                TextColumn::make('price_change')->label(fn () => __('Ціна: було → стало'))->toggleable()
                    ->state(fn (StockSyncItem $item): ?string => self::pair($item->price_from, $item->price_to, true)),
                TextColumn::make('used_price_change')->label(fn () => __('Ціна бв: було → стало'))->toggleable()
                    ->state(fn (StockSyncItem $item): ?string => self::pair($item->used_price_from, $item->used_price_to, true)),
                TextColumn::make('message')->label(fn () => __('Примітка'))->placeholder('—')->toggleable(),
            ])
            ->recordActions([
                $this->createProductAction(),
            ]);
    }

    /**
     * P-667: a row the catalogue does not have yet, entered as a draft product. Only on «Немає в
     * каталозі»: a matched row already has its product, and «обнулено», «неоднозначно» and
     * «непридатний» each mean something other than «ця річ нова для нас».
     *
     * The window asks for ONE thing - the category - because that is the one field of a product the
     * price list cannot carry (the owner, 16.12). Everything else it shows is the row's own words, so
     * that the person confirms what they are looking at rather than a button.
     */
    private function createProductAction(): Action
    {
        return Action::make('createProduct')->label(fn () => __('Створити товар'))
            ->icon(Heroicon::OutlinedPlusCircle)->color('gray')
            ->visible(fn (StockSyncItem $item): bool => $item->status === StockSyncItemStatus::Unmatched)
            ->modalHeading(__('Створити товар із рядка прайса'))
            ->modalDescription(fn (StockSyncItem $item): string => ProductFromSupplierRow::summary($item))
            ->modalSubmitActionLabel(__('Створити чернетку'))
            ->schema([
                Select::make('categoryId')
                    ->label(fn () => __('Категорія'))
                    ->options(fn (): array => CatalogueCategory::query()
                        ->with('translations')
                        ->orderBy('sort')
                        ->orderBy('id')
                        ->get()
                        ->mapWithKeys(fn (CatalogueCategory $category): array => [
                            $category->id => CatalogueCategoryResource::categoryLabel($category),
                        ])
                        ->all())
                    ->searchable()
                    ->native(false)
                    ->required(),
            ])
            ->action(function (StockSyncItem $item, array $data) {
                $maker = app(ProductFromSupplierRow::class);

                // Asked here and not only in `visible()`: between opening the screen and confirming, the
                // catalogue may have gained exactly this identifier - from another row of the same run.
                $blocker = $maker->blocker($item);
                if ($blocker !== null) {
                    Notification::make()->title(__('Товар не створено'))->body($blocker)->warning()->send();

                    return null;
                }

                $product = $maker->create($item, CatalogueCategory::findOrFail($data['categoryId']));

                Notification::make()->title(__('Створено чернетку товару з рядка прайса'))->success()->send();

                return redirect(CatalogueProductResource::getUrl('edit', ['record' => $product]));
            });
    }
}
