<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Rental\Enums\ImageSource;
use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryImage;
use App\Modules\Rental\Models\CatalogueImageRemoval;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * `rental:catalogue:category-images:import` — P-51, docs/tasks/P-51-category-image.md.
 *
 * One `catalogue_category_images` row per legacy `shop_wmimageincat_images`
 * row in scope, `updateOrCreate` by `legacy_id`. Runs after
 * `rental:catalogue:import` (it resolves the category by
 * `CatalogueCategory.legacy_id`).
 *
 * Source: the original from `wa-data/protected` when it exists, otherwise
 * the public 200 px copy with `source = derivative` (see
 * `LegacyCategoryImageFiles`). Because the original is checked first on every
 * run, an original that turns up later replaces the copy on the next run: the
 * path differs between the two (`derivative-` prefix), so the new file is
 * copied and the row repointed. The old copy stays on disk unreferenced, the
 * same choice E-08 made for products.
 *
 * Derivatives come from `ImageDerivativeService::generate()`, the service the
 * product photos use, called with the width measured from the file. File
 * copying and generation are made idempotent by existence checks, as in
 * `ImageImporter`: neither `Storage::put()` nor `generate()` skips files on
 * its own.
 *
 * P-57: a legacy row whose id is in `catalogue_image_removals` with source
 * `category` is skipped and counted, never re-created. The check comes first,
 * before any file lookup.
 *
 * A row with no usable file is never turned into a row pointing nowhere: it is
 * counted, and its id and reason go on the summary.
 */
class CategoryImageImporter
{
    public function __construct(
        private readonly LegacyCategoryImageSource $legacy,
        private readonly LegacyCategoryImageFiles $files,
        private readonly ImageDerivativeService $derivatives,
        private readonly string $disk = 'public',
    ) {}

    public function import(): CategoryImageImportSummary
    {
        $summary = new CategoryImageImportSummary;
        $rows = $this->legacy->rows();

        // The table is UNIQUE on the category. Two legacy rows for one
        // category would need a choice that is the owner's, not ours.
        $duplicated = $rows->groupBy('category_id')->filter(fn ($group) => $group->count() > 1)->keys();
        if ($duplicated->isNotEmpty()) {
            throw new RuntimeException(
                'CategoryImageImporter: more than one legacy image for category legacy_id '.$duplicated->implode(', ').
                '; the schema keeps one picture per category (P-51).'
            );
        }

        $categoryIds = CatalogueCategory::whereNotNull('legacy_id')->pluck('id', 'legacy_id');

        // P-462: the repair category is hand-made (legacy_id NULL, P-311) but its legacy twin's
        // picture is carried over; resolved by slug, and only while the row is not owned.
        if (! $categoryIds->has(RepairServiceCategory::LEGACY_ID) && ($repairId = RepairServiceCategory::localId()) !== null) {
            $categoryIds->put(RepairServiceCategory::LEGACY_ID, $repairId);
        }

        // P-57: a picture a human removed stays removed, as for products (P-52).
        $removed = CatalogueImageRemoval::where('source', ImageSource::Category->value)
            ->pluck('legacy_id')->map(fn ($id) => (int) $id)->flip();

        DB::transaction(function () use ($rows, $categoryIds, $summary, $removed) {
            foreach ($rows as $row) {
                if ($removed->has((int) $row->id)) {
                    $summary->skippedRemovedLegacyIds[] = (int) $row->id;

                    continue;
                }

                $categoryId = $categoryIds[(int) $row->category_id] ?? null;
                if ($categoryId === null) {
                    $summary->skippedNoCategory[] = (int) $row->id;

                    continue;
                }

                // P-57: the table is UNIQUE on the category. If it already holds
                // a picture that is not this legacy row (one uploaded by hand),
                // the manual one wins: named, not overwritten, not a crash.
                $occupied = CatalogueCategoryImage::where('catalogue_category_id', $categoryId)
                    ->where(fn ($q) => $q->whereNull('legacy_id')->orWhere('legacy_id', '!=', (int) $row->id))
                    ->exists();
                if ($occupied) {
                    $summary->skippedOccupiedLegacyIds[] = (int) $row->id;

                    continue;
                }

                $resolved = $this->files->resolve($row);
                if ($resolved['source'] === null) {
                    $summary->skippedNoFile[(int) $row->id] = $resolved['reason'];

                    continue;
                }

                $this->store($summary, $row, (int) $categoryId, $resolved);
            }
        });

        return $summary;
    }

    /**
     * @param  array{source: string, path: string, width: int, height: int, size: int, ext: string}  $resolved
     */
    private function store(CategoryImageImportSummary $summary, object $row, int $categoryId, array $resolved): void
    {
        $name = basename($resolved['path']);
        $destPath = "catalogue/categories/{$categoryId}/".($resolved['source'] === CatalogueCategoryImage::SOURCE_DERIVATIVE ? 'derivative-' : '').$name;

        $disk = Storage::disk($this->disk);
        if (! $disk->exists($destPath)) {
            $disk->put($destPath, file_get_contents($resolved['path']));
            $summary->filesCopied++;
        } else {
            $summary->filesAlreadyPresent++;
        }

        CatalogueCategoryImage::updateOrCreate(
            ['legacy_id' => (int) $row->id],
            [
                'catalogue_category_id' => $categoryId,
                'path' => $destPath,
                'original_filename' => (string) $row->file_name,
                'ext' => $resolved['ext'],
                'width' => $resolved['width'],
                'height' => $resolved['height'],
                'size' => $resolved['size'],
                'source' => $resolved['source'],
            ],
        );

        $summary->imported++;
        $resolved['source'] === CatalogueCategoryImage::SOURCE_ORIGINAL ? $summary->fromOriginal++ : $summary->fromDerivative++;

        if ($this->allDerivativesExist($destPath, $resolved['width'])) {
            $summary->withDerivativesAlreadyPresent++;
        } else {
            $summary->derivativesGenerated += count($this->derivatives->generate($destPath, $this->disk));
        }
    }

    private function allDerivativesExist(string $originalPath, int $width): bool
    {
        foreach ($this->derivatives->applicableWidths($width) as $targetWidth) {
            foreach (array_keys(ImageDerivativeService::FORMATS) as $format) {
                if (! Storage::disk($this->disk)->exists($this->derivatives->derivativePath($originalPath, $targetWidth, $format))) {
                    return false;
                }
            }
        }

        return true;
    }
}
