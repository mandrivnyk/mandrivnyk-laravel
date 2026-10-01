<?php

namespace App\Modules\Rental\Console\Commands;

use App\Models\User;
use App\Modules\Rental\Enums\ImageSource;
use App\Modules\Rental\Models\CatalogueCategoryImage;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueImageRemoval;
use Illuminate\Console\Command;

/**
 * docs/tasks/P-52-deletion-survives-import.md, decision 3: an operator step
 * that records "this legacy photo was removed on purpose" for a photo that
 * was removed *before* the trace existed (legacy_id 2266 on dev). It writes
 * only `catalogue_image_removals`; it never touches `catalogue_images` or
 * files, and refuses a `legacy_id` that still has a live row (remove such a
 * photo through the gallery instead). Idempotent: an existing trace is kept.
 *
 * P-56: the legacy id means nothing without its table, so `--source` is
 * required (`product` or `category`) and there is no default.
 */
class RentalCatalogueImagesMarkRemovedCommand extends Command
{
    protected $signature = 'rental:catalogue:images:mark-removed
        {legacy_id* : shop_product_images.id of the photo removed on purpose}
        {--source= : Whose id it is, required: product (shop_product_images) or category (shop_wmimageincat_images)}
        {--by= : Email of the staff user who removed it (optional; null when omitted)}';

    protected $description = 'Record that legacy photos were removed on purpose, so the importer does not bring them back';

    public function handle(): int
    {
        $source = ImageSource::tryFrom((string) $this->option('source'));
        if ($source === null) {
            $this->components->error('--source is required: '.implode(' or ', array_column(ImageSource::cases(), 'value')).'.');

            return self::FAILURE;
        }

        $userId = null;
        if ($this->option('by') !== null) {
            $userId = User::where('email', $this->option('by'))->value('id');
            if ($userId === null) {
                $this->components->error('No user with that email.');

                return self::FAILURE;
            }
        }

        $ids = array_map('intval', $this->argument('legacy_id'));
        $liveModel = $source === ImageSource::Product ? CatalogueImage::class : CatalogueCategoryImage::class;
        $live = $liveModel::whereIn('legacy_id', $ids)->pluck('legacy_id')->all();
        if ($live !== []) {
            $this->components->error('Still has a live image row, remove it through its own screen: '.implode(', ', $live));

            return self::FAILURE;
        }

        $created = 0;
        foreach ($ids as $legacyId) {
            $removal = CatalogueImageRemoval::firstOrCreate(
                ['source' => $source, 'legacy_id' => $legacyId],
                ['removed_at' => now(), 'removed_by' => $userId],
            );
            $created += $removal->wasRecentlyCreated ? 1 : 0;
        }

        $this->components->info(sprintf('Recorded: %d new, %d already there. legacy_id: %s', $created, count($ids) - $created, implode(', ', $ids)));

        return self::SUCCESS;
    }
}
