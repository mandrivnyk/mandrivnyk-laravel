<?php

namespace App\Modules\Rental\Console\Commands;

use App\Console\Commands\DevGuardedMigrateCommand;
use App\Modules\Rental\Etl\RepairServiceCategory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * P-311: creates the category `remont-turisticheskogo-snaryazheniya` with legacy's text in both
 * languages (see {@see RepairServiceCategory} for why it is a row without `legacy_id`). Idempotent:
 * a category with that slug is left exactly as it is. Without `--apply` it prints the plan and
 * writes nothing. Runs only on the dev database and on test databases, judged by the database
 * name as {@see RentalCatalogueShortNamesFillCommand} does; no flag lifts that.
 */
class RentalCatalogueRepairCategorySeedCommand extends Command
{
    protected $signature = 'rental:catalogue:repair-category:seed
        {--apply : Write the category; without it only the plan is printed}';

    protected $description = 'Create the repair-service category the production site publishes without products (P-311)';

    public function handle(): int
    {
        $database = (string) DB::connection()->getDatabaseName();
        if (! RentalCatalogueShortNamesFillCommand::mayRunOn($database)) {
            $this->components->error("Відмова: на базі ({$database}) категорія не пишеться.");

            return self::FAILURE;
        }

        $exists = RepairServiceCategory::exists();
        $this->line('База: '.$database.'. '.($this->option('apply') ? 'ЗАПИС' : 'ПЛАН (нічого не пишеться)'));
        $this->line($exists ? 'Категорія '.RepairServiceCategory::SLUG.' уже є, не чіпається.' : 'Буде створено '.RepairServiceCategory::SLUG.' (ru + uk).');

        if (! $exists && $this->option('apply')) {
            RepairServiceCategory::create();
            $this->components->info('Створено.');
        }

        return self::SUCCESS;
    }
}
