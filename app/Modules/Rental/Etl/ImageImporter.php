<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * `rental:catalogue:images:import` — docs/tasks/E-07-product-images-etl.md.
 *
 * Idempotent the same way `VariantImporter` is: every `catalogue_images` row
 * is an `updateOrCreate` keyed by `legacy_id`, and the variant pivot is an
 * `updateOrInsert` on the pair the schema already makes unique
 * (`catalogue_product_variant_id`, `catalogue_image_id`). File copies and
 * derivative generation are made idempotent explicitly (`Storage::exists()`
 * checks below) because neither `Storage::put()` nor
 * `ImageDerivativeService::generate()` skip already-written files on their
 * own.
 *
 * Runs after `rental:catalogue:import` (resolves `catalogue_product_id` by
 * `CatalogueProduct.legacy_id`) and, for the variant pivot, after
 * `rental:catalogue:variants:import` (resolves `catalogue_product_variant_id`
 * by `CatalogueProductVariant.legacy_id`).
 *
 * **A legacy row with no locatable file never becomes a `catalogue_images`
 * row.** The card is explicit that this is the whole point of the exercise
 * ("рядок, що вказує в нікуди, гірший за відсутній рядок") — measured
 * 2026-09-25 against the mirror mounted into this container, 514 of the
 * 1 220 rental `shop_product_images` rows have no file `LegacyImageFileLocator`
 * can find (89 products end up with zero copyable photos, not the 6 the
 * card's own legacy-DB-only count expects — see the port report's "Відкриті
 * питання"). Every skip is counted and its `legacy_id` kept on
 * `ImageImportSummary`, never silently dropped.
 */
class ImageImporter
{
    public function __construct(
        private readonly LegacyImageSource $legacy,
        private readonly LegacyImageFileLocator $locator,
        private readonly ImageDerivativeService $derivatives,
        private readonly string $disk = 'public',
    ) {}

    public function import(): ImageImportSummary
    {
        $summary = new ImageImportSummary;

        $fileMap = $this->locator->locate();

        DB::transaction(function () use ($summary, $fileMap) {
            $imageIdMap = $this->importImages($summary, $fileMap);
            $this->importVariantLinks($summary, $imageIdMap);
        });

        return $summary;
    }

    /**
     * @param  array<int, string>  $fileMap  legacy shop_product_images.id => absolute filesystem path
     * @return array<int, int> legacy shop_product_images.id => catalogue_images.id, for rows a file was found for
     */
    private function importImages(ImageImportSummary $summary, array $fileMap): array
    {
        $productIdByLegacyId = CatalogueProduct::whereNotNull('legacy_id')->pluck('id', 'legacy_id');

        $imageIdMap = [];

        foreach ($this->legacy->images() as $row) {
            $legacySourcePath = $fileMap[(int) $row->id] ?? null;

            if ($legacySourcePath === null) {
                $summary->imagesSkippedNoFile++;
                $summary->skippedNoFileLegacyIds[] = (int) $row->id;

                continue;
            }

            $productId = $productIdByLegacyId[(int) $row->product_id] ?? null;
            if ($productId === null) {
                // Every row here comes from a join against shop_prokat, so
                // this should not happen given today's data; guarded rather
                // than assumed, same reasoning as VariantImporter.
                throw new RuntimeException(
                    "ImageImporter: shop_product_images.id={$row->id} belongs to legacy product ".
                    "{$row->product_id}, which has no catalogue_products row. Run rental:catalogue:import first."
                );
            }

            $destPath = "catalogue/{$productId}/".basename($legacySourcePath);

            if (! Storage::disk($this->disk)->exists($destPath)) {
                Storage::disk($this->disk)->put($destPath, file_get_contents($legacySourcePath));
                $summary->filesCopied++;
            } else {
                $summary->filesAlreadyPresent++;
            }

            $width = (int) $row->width > 0 ? (int) $row->width : null;
            $height = (int) $row->height > 0 ? (int) $row->height : null;

            $image = CatalogueImage::updateOrCreate(
                ['legacy_id' => (int) $row->id],
                [
                    'catalogue_product_id' => $productId,
                    'path' => $destPath,
                    'original_filename' => (string) ($row->original_filename ?? basename($legacySourcePath)),
                    'ext' => (string) ($row->ext ?? pathinfo($legacySourcePath, PATHINFO_EXTENSION)),
                    'width' => $width,
                    'height' => $height,
                    'size' => $row->size !== null ? (int) $row->size : null,
                    'sort' => (int) $row->sort,
                ],
            );
            $imageIdMap[(int) $row->id] = $image->id;
            $summary->imagesImported++;

            if ($this->allDerivativesExist($destPath, $width)) {
                $summary->imagesWithDerivativesAlreadyPresent++;
            } else {
                $written = $this->derivatives->generate($destPath, $this->disk);
                $summary->derivativesGenerated += count($written);
            }
        }

        return $imageIdMap;
    }

    private function allDerivativesExist(string $originalPath, ?int $width): bool
    {
        foreach ($this->derivatives->applicableWidths($width) as $targetWidth) {
            foreach (array_keys(ImageDerivativeService::FORMATS) as $format) {
                $path = $this->derivatives->derivativePath($originalPath, $targetWidth, $format);
                if (! Storage::disk($this->disk)->exists($path)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  array<int, int>  $imageIdMap  legacy shop_product_images.id => catalogue_images.id
     */
    private function importVariantLinks(ImageImportSummary $summary, array $imageIdMap): void
    {
        $variantIdByLegacyId = CatalogueProductVariant::whereNotNull('legacy_id')->pluck('id', 'legacy_id');

        foreach ($this->legacy->variantImageLinks() as $row) {
            $catalogueImageId = $imageIdMap[(int) $row->image_id] ?? null;
            if ($catalogueImageId === null) {
                // The image row this SKU points at has no file on disk —
                // importImages() already counted it in skippedNoFileLegacyIds.
                $summary->variantLinksSkippedNoImage++;
                $summary->skippedVariantLinkSkuIds[] = (int) $row->sku_id;

                continue;
            }

            $variantId = $variantIdByLegacyId[(int) $row->sku_id] ?? null;
            if ($variantId === null) {
                throw new RuntimeException(
                    "ImageImporter: shop_product_skus.id={$row->sku_id} has no matching catalogue_product_variants ".
                    'row. Run rental:catalogue:variants:import first.'
                );
            }

            DB::table('catalogue_variant_image')->updateOrInsert(
                [
                    'catalogue_product_variant_id' => $variantId,
                    'catalogue_image_id' => $catalogueImageId,
                ],
                ['sort' => 0],
            );
            $summary->variantLinksImported++;
        }
    }
}
