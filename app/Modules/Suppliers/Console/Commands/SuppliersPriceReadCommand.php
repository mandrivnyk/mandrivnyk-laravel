<?php

namespace App\Modules\Suppliers\Console\Commands;

use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\ColumnMap;
use App\Modules\Suppliers\PriceList\PriceProfile;
use App\Modules\Suppliers\PriceList\PriceRows;
use App\Modules\Suppliers\PriceList\SheetReader;
use Illuminate\Console\Command;

/**
 * P-486: reads a price list and SAYS what is in it. Nothing is matched, nothing is written - this is the
 * instrument the card's owner check asks for («звіт картки з розбором справжнього прайсу»), and it is
 * also how the numbers in that report were measured.
 *
 * It takes the layout either from a stored supplier profile (`--supplier=<code>`) or from the options,
 * so a file can be looked at before any profile exists for it. From a profile it reads only what
 * {@see PriceProfile} needs - the sheet, the skipped rows, the columns and the coefficients. The
 * source, the login, the password and the auth url are never touched and never printed: those are live
 * credentials of a third party (CLAUDE.md).
 */
class SuppliersPriceReadCommand extends Command
{
    protected $signature = 'suppliers:price:read
        {path : the price list file}
        {--supplier= : the code of a stored profile to read the layout from}
        {--sheet=0 : sheet number, zero-based}
        {--skip=0 : how many rows at the top are not items}
        {--match=barcode : which column is the key - barcode or vendor_code}
        {--barcode= : column of the barcode, a number (0) or a letter (A)}
        {--vendor-code= : column of the supplier article}
        {--name= : column of the name}
        {--brand= : column of the brand}
        {--price= : column of the price}
        {--quantity= : column of the quantity}
        {--quantity-mode=number : number, flag or constant}
        {--default-quantity=0 : the constant quantity, and what a flag means}
        {--multiplier=1 : the supplier price coefficient}
        {--show=10 : how many items to print}';

    protected $description = 'Прочитати прайс постачальника й показати, що в ньому (нічого не записує)';

    public function handle(): int
    {
        $path = (string) $this->argument('path');
        if (! is_file($path) || ! is_readable($path)) {
            $this->error('Файл не знайдено або немає прав на читання: '.$path);

            return self::FAILURE;
        }
        if (! SheetReader::isSupported($path)) {
            $this->warn('Розширення не з перелічених (xlsx, xls, yml, xml) — читач вибереться за сигнатурою.');
        }

        $profile = $this->profile();
        $sheet = SheetReader::open($path);
        $names = $sheet->sheetNames();

        $this->line('файл:      '.basename($path).'  '.number_format((int) filesize($path), 0, '.', ' ').' байт');
        $this->line('читач:     '.class_basename($sheet));
        $this->line('аркуші:    '.count($names).' — '.implode(' · ', $names));

        $rows = $sheet->readSheet($profile->sheetIndex);
        $items = PriceRows::of($rows, $profile);
        $aggregated = PriceRows::aggregate($items);

        $this->line('аркуш:     №'.($profile->sheetIndex + 1).', пропущено рядків: '.$profile->skipRows);
        $this->line('рядків:    '.count($rows));
        $this->line('чинних:    '.count($items).'   (рядок без числової ціни або без ключа — не позиція)');
        $this->line('зведених:  '.count($aggregated).'   (однаковий ключ — одна позиція, кількість додається)');
        $this->line('кількість: '.array_sum(array_column($aggregated, 'quantity')).' одиниць за зведеними позиціями');

        $show = max(0, (int) $this->option('show'));
        if ($show > 0 && $items !== []) {
            $this->newLine();
            $this->table(
                ['рядок', 'ключ', 'штрихкод', 'артикул', 'назва', 'ціна', 'к-ть'],
                array_map(fn (array $item): array => [
                    $item['row_number'], $item['match_key'], $item['barcode'], $item['vendor_code'],
                    mb_substr($item['name'], 0, 40), $item['price'], $item['quantity'],
                ], array_slice($items, 0, $show)),
            );
        }

        return self::SUCCESS;
    }

    private function profile(): PriceProfile
    {
        $code = (string) $this->option('supplier');
        if ($code !== '') {
            $supplier = StockSyncSupplier::where('code', $code)->first();
            if ($supplier === null) {
                throw new \RuntimeException('Немає профілю з кодом '.$code);
            }
            $this->line('профіль:   '.$code.' — розкладка з бази');

            return PriceProfile::of($supplier);
        }

        $map = ['match' => (string) $this->option('match'), 'quantity_mode' => (string) $this->option('quantity-mode')];
        foreach (ColumnMap::FIELDS as $field) {
            $option = str_replace('_', '-', $field);
            if ($this->hasOption($option) && (string) $this->option($option) !== '') {
                $map[$field] = (string) $this->option($option);
            }
        }

        return PriceProfile::fromArray([
            'column_map' => $map,
            'sheet_index' => (int) $this->option('sheet'),
            'skip_rows' => (int) $this->option('skip'),
            'price_multiplier' => (float) $this->option('multiplier'),
            'default_quantity' => (int) $this->option('default-quantity'),
        ]);
    }
}
