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
            ->query(fn (): Builder => StockSyncItem::query()->where('stock_sync_run_id', $this->runId))
            ->defaultSort(fn (Builder $query) => $query->orderBy('row_number')->orderBy('id'))
            ->columns([
                TextColumn::make('row_number')->label('Рядок')->toggleable(),
                TextColumn::make('status')->label('Стан')->badge()
                    ->formatStateUsing(fn (StockSyncItemStatus $state): string => match ($state) {
                        StockSyncItemStatus::Matched => 'Зіставлено',
                        StockSyncItemStatus::Unmatched => 'Немає в каталозі',
                        StockSyncItemStatus::Ambiguous => 'Неоднозначно',
                        StockSyncItemStatus::Invalid => 'Непридатний',
                        StockSyncItemStatus::Zeroed => 'Обнулено',
                    }),
                TextColumn::make('vendor_code')->label('Артикул')->placeholder('—')->toggleable(),
                TextColumn::make('name')->label('Назва')->placeholder('—')->toggleable(),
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
