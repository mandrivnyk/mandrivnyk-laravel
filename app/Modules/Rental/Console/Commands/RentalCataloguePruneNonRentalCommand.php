<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * P-46 (owner decision 2026-10-01): a one-off clean-up of the products an
 * earlier import already created and that the importer no longer reads
 * (`LegacyRentalScope`) — neither rented nor published. The import's
 * `updateOrCreate` never deletes, so selecting them out only closes the
 * future; this closes what is already there.
 *
 * Only imported rows are candidates (`legacy_id IS NOT NULL`): a product made
 * by hand in the admin that happens to be unpublished and not rented is a
 * draft, not legacy debris. Deletion goes through the model so the standing
 * semantics of P-23/P-16 apply: the rows go with the product (cascades), the
 * files on disk stay. A product held back by a restricting foreign key (a
 * fleet unit, an occupancy) is reported and skipped, never forced.
 *
 * Idempotent: a second run finds nothing. Needs no legacy connection.
 */
class RentalCataloguePruneNonRentalCommand extends Command
{
    protected $signature = 'rental:catalogue:prune-non-rental
        {--dry-run : Only list what would be deleted}';

    protected $description = 'Delete imported catalogue products that are neither rented nor published (P-46)';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $candidates = CatalogueProduct::query()
            ->whereNotNull('legacy_id')
            ->where('is_rentable', false)
            ->where('is_published', false)
            ->orderBy('legacy_id')
            ->get();

        if ($candidates->isEmpty()) {
            $this->components->info('Nothing to prune: no imported product is both not rented and not published.');
            $this->summary();

            return self::SUCCESS;
        }

        $deleted = [];
        $blocked = [];
        foreach ($candidates as $product) {
            if ($dry) {
                $deleted[] = $product->legacy_id;

                continue;
            }
            try {
                DB::transaction(fn () => $product->delete());
                $deleted[] = $product->legacy_id;
            } catch (QueryException) {
                $blocked[] = $product->legacy_id;
            }
        }

        $this->components->info(sprintf(
            '%s: %d (legacy_id: %s)',
            $dry ? 'Would delete' : 'Deleted',
            count($deleted),
            implode(', ', $deleted) ?: '-',
        ));
        if ($blocked !== []) {
            $this->components->error(sprintf(
                'Held back by a restricting reference, not deleted: %d (legacy_id: %s)',
                count($blocked),
                implode(', ', $blocked),
            ));
        }
        $this->summary();

        return $blocked === [] ? self::SUCCESS : self::FAILURE;
    }

    private function summary(): void
    {
        $this->line(sprintf(
            'catalogue_products: %d, rental_tariffs: %d, is_rentable true/false: %d/%d, is_published true/false: %d/%d',
            CatalogueProduct::count(),
            DB::table('rental_tariffs')->count(),
            CatalogueProduct::where('is_rentable', true)->count(),
            CatalogueProduct::where('is_rentable', false)->count(),
            CatalogueProduct::where('is_published', true)->count(),
            CatalogueProduct::where('is_published', false)->count(),
        ));
    }
}
