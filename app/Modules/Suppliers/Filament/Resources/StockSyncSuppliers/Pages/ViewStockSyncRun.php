<?php

namespace App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages;

use App\Modules\Suppliers\Enums\StockSyncItemStatus;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use App\Modules\Suppliers\Models\StockSyncItem;
use App\Modules\Suppliers\Models\StockSyncRun;
use Filament\Actions\Action;
use Filament\Resources\Pages\Page;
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
        return 'Прогін #'.$this->runId;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')->label('Усі прогони')->color('gray')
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

        return $translations === null
            ? null
            : self::words($translations->firstWhere('locale', 'ru')?->name)
                ?? self::words($translations->firstWhere('locale', 'uk')?->name);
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
                TextColumn::make('row_number')->label('Рядок')->placeholder('—')->toggleable()
                    ->state(fn (StockSyncItem $item): ?string => $item->status === StockSyncItemStatus::Zeroed
                        ? null
                        : (string) $item->row_number),
                TextColumn::make('status')->label('Стан')->badge()
                    ->formatStateUsing(fn (StockSyncItemStatus $state): string => match ($state) {
                        StockSyncItemStatus::Matched => 'Зіставлено',
                        StockSyncItemStatus::Unmatched => 'Немає в каталозі',
                        StockSyncItemStatus::Ambiguous => 'Неоднозначно',
                        StockSyncItemStatus::Invalid => 'Непридатний',
                        StockSyncItemStatus::Zeroed => 'Обнулено',
                    }),
                TextColumn::make('vendor_code')->label('Артикул')->placeholder('—')->toggleable()
                    ->state(fn (StockSyncItem $item): ?string => self::words($item->vendor_code) ?? self::words($item->variant?->article)),
                TextColumn::make('name')->label('Назва')->placeholder('—')->toggleable()
                    ->state(fn (StockSyncItem $item): ?string => self::words($item->name) ?? self::productName($item)),
                TextColumn::make('stock_change')->label('Залишок: було → стало')->toggleable()
                    ->state(fn (StockSyncItem $item): ?string => self::pair($item->stock_from, $item->stock_to, false)),
                TextColumn::make('price_change')->label('Ціна: було → стало')->toggleable()
                    ->state(fn (StockSyncItem $item): ?string => self::pair($item->price_from, $item->price_to, true)),
                TextColumn::make('used_price_change')->label('Ціна бв: було → стало')->toggleable()
                    ->state(fn (StockSyncItem $item): ?string => self::pair($item->used_price_from, $item->used_price_to, true)),
                TextColumn::make('message')->label('Примітка')->placeholder('—')->toggleable(),
            ]);
    }
}
