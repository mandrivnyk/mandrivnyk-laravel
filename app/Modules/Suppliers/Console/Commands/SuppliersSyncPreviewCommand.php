<?php

namespace App\Modules\Suppliers\Console\Commands;

use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\Source\FetchedFile;
use App\Modules\Suppliers\Sync\PreviewReport;
use App\Modules\Suppliers\Sync\PreviewRun;
use Illuminate\Console\Command;

/**
 * P-489: the dry run as a COMMAND, not a screen. The legacy module already works without its admin
 * (`cli/stocksync.php`, 93 lines), so the first useful step here is the same; a screen is a separate
 * card and may turn out not to be needed at all.
 *
 * Everything it prints is a difference: «було 3 → стане 0», «було 1 200 → стане 1 320». The rows that
 * did NOT match are printed by name, because on a real price list they are the majority and the point.
 *
 * `--no-save` leaves no trace: no run row, no item rows. That is the only form that may be pointed at
 * the development database, where nothing at all may be written (CLAUDE.md).
 */
class SuppliersSyncPreviewCommand extends Command
{
    protected $signature = 'suppliers:sync:preview
        {supplier : the profile code}
        {--file= : a price list file to use instead of the profile source}
        {--no-save : do not write the run and its rows}
        {--show=20 : how many rows of each kind to print}';

    protected $description = 'Пробний прогін прайсу: показати, що змінилось би, і не змінити нічого';

    public function handle(): int
    {
        $supplier = StockSyncSupplier::where('code', (string) $this->argument('supplier'))->first();
        if ($supplier === null) {
            $this->error('Немає профілю з кодом '.$this->argument('supplier'));

            return self::FAILURE;
        }

        $path = (string) $this->option('file');
        $file = $path === '' ? null : new FetchedFile($path, basename($path));
        if ($file !== null && ! is_file($path)) {
            $this->error('Файл не знайдено: '.$path);

            return self::FAILURE;
        }

        $report = PreviewRun::of($supplier, $file, save: ! $this->option('no-save'));
        $this->print($report, $supplier);

        return self::SUCCESS;
    }

    private function print(PreviewReport $report, StockSyncSupplier $supplier): void
    {
        $c = $report->counters;
        $this->line('постачальник:  '.$report->supplierCode.'   режим: preview   джерело: '.$supplier->source_type?->value);
        $this->line('файл:          '.$report->fileName);
        $this->line('запуск:        '.($report->runId === null ? 'не збережено (--no-save)' : '#'.$report->runId));
        $this->newLine();
        $this->line('рядків у аркуші:   '.$c['rows_total']);
        $this->line('чинних позицій:    '.$c['rows_valid'].'   (після зведення однакових ключів)');
        $this->line('зіставлено:        '.$c['rows_matched']);
        $this->line('немає в каталозі:  '.$c['rows_unmatched']);
        $this->line('неоднозначних:     '.$c['rows_ambiguous']);
        $this->newLine();
        $this->line('змінило б залишок: '.$c['skus_stock'].($supplier->update_stock ? '' : '   (update_stock вимкнено)'));
        $this->line('змінило б ціну:    '.$c['skus_price'].($supplier->update_price ? '' : '   (update_price вимкнено)'));
        $this->line('ціну вживаного:    '.$c['skus_used'].($supplier->used_update ? '' : '   (used_update вимкнено)'));
        $this->line('обнулилось би:     '.$c['skus_zeroed'].($supplier->zero_missing ? '' : '   (zero_missing вимкнено)'));

        $show = max(0, (int) $this->option('show'));
        $changing = $report->changing();
        if ($show > 0 && $changing !== []) {
            $this->newLine();
            $this->line('ЩО ЗМІНИЛОСЬ БИ (різницею, не новим значенням):');
            $this->table(['рядок', 'ключ', 'назва', 'залишок', 'ціна', 'ціна б/в'], array_map(fn (array $row): array => [
                $row['row_number'],
                $row['key'],
                mb_substr($row['name'], 0, 36),
                self::diff($row['changes']['stock'] ?? null),
                self::diff($row['changes']['price'] ?? null),
                implode(' · ', array_map(fn (array $used): string => self::diff($used), $row['changes']['used'] ?? [])),
            ], array_slice($changing, 0, $show)));
        }

        $shared = array_values(array_filter($report->sharedTargets(), fn (array $target): bool => $target['changes'] !== []));
        if ($show > 0 && $shared !== []) {
            $this->newLine();
            $this->line('СПІЛЬНИЙ КЛЮЧ — оновляться всі нові варіанти (різницею), '.count($shared).', перші '.min($show, count($shared)).':');
            $this->table(['рядок', 'ключ', 'варіант', 'залишок', 'ціна'], array_map(fn (array $target): array => [
                $target['row']['row_number'], $target['row']['key'], $target['variant_id'],
                self::diff($target['changes']['stock'] ?? null), self::diff($target['changes']['price'] ?? null),
            ], array_slice($shared, 0, $show)));
        }

        foreach (['unmatched' => 'НЕМАЄ В КАТАЛОЗІ', 'ambiguous' => 'НЕОДНОЗНАЧНІ'] as $status => $title) {
            $rows = $report->of($status);
            if ($show === 0 || $rows === []) {
                continue;
            }
            $this->newLine();
            $this->line($title.' — '.count($rows).', перші '.min($show, count($rows)).':');
            $this->table(['рядок', 'ключ', 'назва', 'ціна', 'к-ть', 'кандидатів'], array_map(fn (array $row): array => [
                $row['row_number'], $row['key'], mb_substr($row['name'], 0, 40), $row['price'], $row['quantity'], $row['candidates'],
            ], array_slice($rows, 0, $show)));
        }

        if ($report->zeroed !== [] && $show > 0) {
            $this->newLine();
            $this->line('ОБНУЛИЛОСЬ БИ — '.count($report->zeroed).', перші '.min($show, count($report->zeroed)).':');
            $this->table(['варіант', 'товар', 'залишок'], array_map(fn (array $row): array => [
                $row['variant_id'], $row['product_id'], self::diff(['from' => $row['stock_from'], 'to' => $row['stock_to']]),
            ], array_slice($report->zeroed, 0, $show)));
        }

        $this->newLine();
        $this->line('у каталог не записано жодного рядка: це пробний прогін (P-489).');
    }

    /** @param  array{from: mixed, to: mixed}|null  $change */
    private static function diff(?array $change): string
    {
        if ($change === null) {
            return '';
        }
        $say = fn (mixed $value): string => $value === null ? 'не рахується' : (string) $value;

        return $say($change['from']).' → '.$say($change['to']);
    }
}
