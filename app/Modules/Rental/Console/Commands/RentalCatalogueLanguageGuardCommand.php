<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Catalogue\LanguageReadiness;
use Illuminate\Console\Command;

/**
 * P-302: the guard. Fails (exit 1) when an ACTIVE product or category has no name in
 * either language, because the storefront would print an empty title. A missing summary
 * or description does not fail it: that is the normal state of dozens of records.
 * Inactive records are only reported by the screen, not by this guard: it goes red on
 * them the day publication is widened, which is the intended behaviour.
 * Read-only.
 */
class RentalCatalogueLanguageGuardCommand extends Command
{
    protected $signature = 'rental:catalogue:language-guard';

    protected $description = 'Fail when an active product or category has no name in uk or ru (the storefront would print an empty title)';

    public function handle(): int
    {
        $bad = LanguageReadiness::namelessActive();

        foreach ($bad as $row) {
            $this->components->error("{$row['kind']} {$row['label']} ({$row['slug']}): no name in ".implode(', ', $row['locales']));
        }
        if ($bad->isEmpty()) {
            $this->components->info('Every active product and category has a name in uk and ru.');
        }

        return $bad->isEmpty() ? self::SUCCESS : self::FAILURE;
    }
}
