<?php

namespace App\Modules\Suppliers\Console\Commands;

use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\Source\FetchedFile;
use App\Modules\Suppliers\Sync\ApplyRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * P-490: the command that really writes. It names the DATABASE it is about to change and asks, because
 * «відсутність змінної не є наміром» (CLAUDE.md): without an answer, or without `--yes`, it writes
 * nothing. The plan it applies is the dry run's own (P-489), and it prints the difference between the
 * two - which must be zero.
 */
class SuppliersSyncApplyCommand extends Command
{
    protected $signature = 'suppliers:sync:apply
        {supplier : the profile code}
        {--file= : a price list file to use instead of the profile source}
        {--yes : do not ask for confirmation; for a scheduled or scripted run}';

    protected $description = 'Застосувати прайс до каталогу: залишок і ціна (вживаним — лише ціна)';

    public function handle(): int
    {
        $supplier = StockSyncSupplier::where('code', (string) $this->argument('supplier'))->first();
        if ($supplier === null) {
            $this->error('Немає профілю з кодом '.$this->argument('supplier'));

            return self::FAILURE;
        }

        $database = DB::connection()->getDatabaseName();
        $this->warn('Ця команда ЗМІНИТЬ каталог у базі: '.$database);
        if (! $this->option('yes') && ! $this->confirm('Застосувати прайс «'.$supplier->code.'» до цієї бази?', false)) {
            $this->line('Нічого не записано. Пробний прогін: php artisan suppliers:sync:preview '.$supplier->code);

            return self::FAILURE;
        }

        $path = (string) $this->option('file');
        if ($path !== '' && ! is_file($path)) {
            $this->error('Файл не знайдено: '.$path);

            return self::FAILURE;
        }

        $result = ApplyRun::of($supplier, $path === '' ? null : new FetchedFile($path, basename($path)));
        $plan = $result->plan->counters;

        $this->newLine();
        $this->line('запуск:            #'.$result->runId.'   режим: import   база: '.$database);
        $this->line('зіставлено:        '.$plan['rows_matched'].' із '.$plan['rows_valid'].' чинних позицій');
        $this->line('залишок змінено:   '.$result->written['stock'].'   (план '.$plan['skus_stock'].')');
        $this->line('ціну змінено:      '.$result->written['price'].'   (план '.$plan['skus_price'].')');
        $this->line('ціну вживаних:     '.$result->written['used'].'   (план '.$plan['skus_used'].') — лише ціна, залишок вживаного не чіпається');
        $this->line('обнулено зниклих:  '.$result->written['zeroed'].'   (план '.$plan['skus_zeroed'].')');

        if (! $result->ok) {
            $this->error('Прогін обірвався, каталог не змінений: '.$result->error);

            return self::FAILURE;
        }
        $drift = array_filter($result->drift());
        if ($drift !== []) {
            $this->error('Записано не те, що показував пробний прогін: '.json_encode($drift));

            return self::FAILURE;
        }
        $this->info('Записано рівно те, що показував пробний прогін.');

        return self::SUCCESS;
    }
}
