<?php

namespace App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages;

use App\Modules\Rental\ShopTime;
use App\Modules\Suppliers\Enums\StockSyncRunMode;
use App\Modules\Suppliers\Enums\StockSyncRunStatus;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use App\Modules\Suppliers\Models\StockSyncRun;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\Source\FetchFailure;
use App\Modules\Suppliers\PriceList\Source\SavedPriceFile;
use App\Modules\Suppliers\Profile\SupplierProfileForm;
use App\Modules\Suppliers\Sync\ApplyRun;
use App\Modules\Suppliers\Sync\PreviewRun;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * docs/tasks/P-534: the runs of the sync on a screen - the legacy's "Імпорт" tab (`Runs`, `Import`, `PriceFileDelete`).
 *
 * A PAGE OF THE PROFILES' RESOURCE, not a resource and not a panel page, for one reason: it lives under the power
 * that opens the profiles (`StockSyncSupplierResource::canAccess()`, ADR 0031) without a place of its own in
 * `PowerLayout`, and the snapshot of the access does not move.
 *
 * THE SCREEN COUNTS NOTHING. Every number in the list is a column of `stock_sync_runs`; the one derived value, how long
 * a run lasted, is computed by the database (`TIMESTAMPDIFF` in the query), not by the view. The screen launches what
 * exists - {@see PreviewRun} and {@see ApplyRun}, the same two calls the commands make - and reports what they return.
 * `keep_runs` (how many runs are kept) is a setting of another tab and is not here.
 */
class ListStockSyncRuns extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string $resource = StockSyncSupplierResource::class;

    protected string $view = 'filament.suppliers.runs';

    public function getTitle(): string|Htmlable
    {
        return __('Прогони синхронізації');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => StockSyncRun::query()
                ->select('stock_sync_runs.*')
                ->selectRaw('TIMESTAMPDIFF(SECOND, stock_sync_runs.started_at, stock_sync_runs.finished_at) as took_seconds')
                ->with(['supplier', 'user']))
            ->defaultSort('started_at', 'desc')
            ->recordUrl(fn (StockSyncRun $run): string => StockSyncSupplierResource::getUrl('run', ['record' => $run->id]))
            ->columns([
                // P-237: the column stores UTC; the point's clock is what the manager reads, so the zone is named here.
                TextColumn::make('started_at')->label(fn () => __('Коли'))->dateTime('d.m.Y H:i:s')->timezone(ShopTime::zone())->sortable()->toggleable(),
                TextColumn::make('supplier.name')->label(fn () => __('Профіль'))->toggleable(),
                TextColumn::make('mode')->label(fn () => __('Режим'))->toggleable()
                    ->formatStateUsing(fn (StockSyncRunMode $state): string => self::modeLabel($state)),
                TextColumn::make('source_type')->label(fn () => __('Джерело'))->toggleable()
                    ->formatStateUsing(fn ($state): string => SupplierProfileForm::translated(SupplierProfileForm::sourceTypes())[$state?->value] ?? ''),
                TextColumn::make('file_name')->label(fn () => __('Файл'))->toggleable(),
                TextColumn::make('status')->label(fn () => __('Стан'))->badge()->toggleable()
                    ->formatStateUsing(fn (StockSyncRunStatus $state): string => self::statusLabel($state))
                    ->color(fn (StockSyncRunStatus $state): string => match ($state) {
                        StockSyncRunStatus::Done => 'success',
                        StockSyncRunStatus::Failed => 'danger',
                        StockSyncRunStatus::Running => 'warning',
                    }),
                TextColumn::make('rows_total')->label(fn () => __('Рядків у файлі'))->numeric()->toggleable(),
                TextColumn::make('rows_matched')->label(fn () => __('Зіставлено'))->numeric()->toggleable(),
                TextColumn::make('skus_stock')->label(fn () => __('Залишків'))->numeric()->toggleable(),
                TextColumn::make('skus_price')->label(fn () => __('Цін'))->numeric()->toggleable(),
                TextColumn::make('skus_used')->label(fn () => __('Цін бв'))->numeric()->toggleable(),
                TextColumn::make('skus_zeroed')->label(fn () => __('Обнулено'))->numeric()->toggleable(),
                TextColumn::make('user.name')->label(fn () => __('Хто запустив'))->placeholder('—')->toggleable(),
                TextColumn::make('took_seconds')->label(fn () => __('Тривало'))->placeholder('—')->suffix(' '.__('с'))->toggleable(),
            ])
            ->filters([
                SelectFilter::make('stock_sync_supplier_id')->label(fn () => __('Профіль'))
                    ->options(fn (): array => StockSyncSupplier::orderBy('sort')->orderBy('id')->pluck('name', 'id')->all()),
            ]);
    }

    public static function modeLabel(StockSyncRunMode $mode): string
    {
        return $mode === StockSyncRunMode::Import ? __('Застосування') : __('Перегляд');
    }

    public static function statusLabel(StockSyncRunStatus $status): string
    {
        return match ($status) {
            StockSyncRunStatus::Done => __('Готово'),
            StockSyncRunStatus::Failed => __('Помилка'),
            StockSyncRunStatus::Running => __('Виконується'),
        };
    }

    /** @return array<int, string> */
    private function profiles(): array
    {
        return StockSyncSupplier::orderBy('sort')->orderBy('id')->pluck('name', 'id')->all();
    }

    /** @return array<int, string> the profiles that keep a price list now: "name - file - time", as the legacy says it */
    private function profilesWithAFile(): array
    {
        $options = [];
        foreach (StockSyncSupplier::orderBy('sort')->orderBy('id')->get() as $profile) {
            $meta = SavedPriceFile::meta($profile);
            if ($meta !== null && SavedPriceFile::get($profile) !== null) {
                $options[$profile->id] = $profile->name.' — '.($meta['orig_name'] ?? '').' · '.($meta['datetime'] ?? '');
            }
        }

        return $options;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')->label(fn () => __('Перевірити залишки'))->color('gray')
                ->modalHeading(__('Перевірити залишки'))
                ->modalDescription(__('Каталог не змінюється. Прогін і його рядки залишаться в журналі.'))
                ->schema([Select::make('supplier')->label(fn () => __('Профіль'))->options(fn (): array => $this->profiles())->required()])
                ->action(fn (array $data) => $this->launch((int) $data['supplier'], apply: false)),

            Action::make('apply')->label(fn () => __('Імпортувати в каталог'))
                ->requiresConfirmation()
                ->modalHeading(__('Імпортувати в каталог'))
                ->modalDescription(fn (): string => __('Це ЗМІНИТЬ каталог у базі: :database. Залишки й ціни стануть такими, як у прайсі.', ['database' => DB::connection()->getDatabaseName()]))
                ->modalSubmitActionLabel(__('Змінити каталог'))
                ->schema([Select::make('supplier')->label(fn () => __('Профіль'))->options(fn (): array => $this->profiles())->required()])
                ->action(fn (array $data) => $this->launch((int) $data['supplier'], apply: true)),

            Action::make('forgetFile')->label(fn () => __('Видалити збережений файл'))->color('danger')
                ->visible(fn (): bool => $this->profilesWithAFile() !== [])
                ->requiresConfirmation()
                ->modalDescription(__('Збережений файл прайсу буде стерто. Прогони й їхні рядки лишаться.'))
                ->schema([Select::make('supplier')->label(fn () => __('Профіль'))->options(fn (): array => $this->profilesWithAFile())->required()])
                ->action(function (array $data): void {
                    SavedPriceFile::forget((int) $data['supplier']);
                    Notification::make()->title(__('Збережений файл видалено.'))->success()->send();
                }),

            Action::make('profiles')->label(fn () => __('Профілі'))->color('gray')
                ->url(StockSyncSupplierResource::getUrl('index')),
        ];
    }

    private function launch(int $supplierId, bool $apply): void
    {
        $supplier = StockSyncSupplier::find($supplierId);
        if ($supplier === null) {
            return;
        }

        try {
            if (! $apply) {
                $report = PreviewRun::of($supplier, userId: auth()->id());
                Notification::make()->success()->title(__('Перегляд готово: прогін #:id', ['id' => $report->runId]))
                    ->body(__('Зіставлено :matched із :valid чинних позицій. Каталог не змінено.', ['matched' => $report->counters['rows_matched'], 'valid' => $report->counters['rows_valid']]))->send();

                return;
            }

            $result = ApplyRun::of($supplier, userId: auth()->id());
        } catch (FetchFailure $failure) {
            Notification::make()->danger()->title(__('Прогін не почався'))->body($failure->translated())->send();

            return;
        } catch (Throwable $other) {
            // A reader's own complaint (a damaged archive): the file arrived, so it is not a fetch reason.
            Notification::make()->danger()->title(__('Прогін не вдався'))->body(mb_substr($other->getMessage(), 0, 300))->send();

            return;
        }

        $written = $result->written;
        $summary = __('залишок :stock, ціна :price, ціна бв :used, обнулено :zeroed', ['stock' => $written['stock'], 'price' => $written['price'], 'used' => $written['used'], 'zeroed' => $written['zeroed']]);
        $result->ok
            ? Notification::make()->success()->title(__('Каталог змінено: прогін #:id', ['id' => $result->runId]))->body($summary)->send()
            : Notification::make()->danger()->title(__('Прогін обірвався, каталог не змінений: #:id', ['id' => $result->runId]))->body($result->error)->send();
    }
}
