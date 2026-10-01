<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Enums\ImageSource;
use App\Modules\Rental\Models\CatalogueImageRemoval;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * `rental:catalogue:images:import` — docs/tasks/E-07-product-images-etl.md,
 * extended by docs/tasks/E-08-images-from-derivatives.md.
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
 * **Source priority: the legacy original always wins.** `$fileMap`
 * (`LegacyImageFileLocator`, `wa-data/protected`) is checked first for every
 * row; `$derivativeMap` (`LegacyImageDerivativeLocator`, `wa-data/public`) is
 * only consulted when no original was found. This single ordering is also
 * E-08's whole answer to "what happens if an original shows up later": a row
 * already imported with `source = derivative` simply gets re-resolved to the
 * original branch on the next run — new `path`, `source` flips to
 * `original`, width/height/size come from the legacy row again — the moment
 * `LegacyImageFileLocator` can find its file. No separate migration path is
 * needed. The old derivative file (and its derivatives) is left on disk,
 * unreferenced — same "state it, don't silently leak it" choice `P-16`
 * already made for deleted products (see `CatalogueImage`'s docblock); a
 * cleanup pass is a separate concern, outside this card's scope.
 *
 * **A legacy row a human removed is never created again** (P-52): its
 * `legacy_id` is in `catalogue_image_removals`, written by
 * `GalleryEditor::deleteImage()`. The importer skips it before any file
 * lookup and reports the count and ids on `ImageImportSummary`. The trace is
 * a table, not the state of the disk, because an empty database has neither
 * rows nor files and would read as one big deliberate removal.
 *
 * **A legacy row with no locatable file — neither original nor a usable
 * copy — never becomes a `catalogue_images` row.** The card is explicit that
 * this is the whole point of the exercise ("рядок, що вказує в нікуди,
 * гірший за відсутній рядок"). Measured 2026-09-25 against the mirror
 * mounted into this container: of 1 220 rental `shop_product_images` rows,
 * 706 have a surviving original and, since E-09 widened
 * `LegacyDerivativeSelector`'s accepted formats to `jpg`/`jpeg`/`webp`/`png`/`gif`,
 * all remaining **514** resolve to a copy — nothing is left skipped for lack
 * of an accepted format. (E-08 shipped with `jpg`/`webp` only and left 9
 * GIF-only rows skipped; E-09 closed that gap — see
 * `LegacyDerivativeSelector`'s docblock.) A row can still end up with no
 * source at all if `wa-data` genuinely has neither an original nor any copy
 * for it; every such skip is counted and its `legacy_id`, with a reason,
 * kept on `ImageImportSummary` (`skippedNoFileLegacyIds`,
 * `skippedNoFileReasons`) — never silently dropped.
 */
class ImageImporter
{
    public function __construct(
        private readonly LegacyImageSource $legacy,
        private readonly LegacyImageFileLocator $locator,
        private readonly LegacyImageDerivativeLocator $derivativeLocator,
        private readonly LegacyDerivativeSelector $selector,
        private readonly ImageDerivativeService $derivatives,
        private readonly string $disk = 'public',
    ) {}

    public function import(): ImageImportSummary
    {
        $summary = new ImageImportSummary;

        $fileMap = $this->locator->locate();
        $derivativeMap = $this->derivativeLocator->locate();

        DB::transaction(function () use ($summary, $fileMap, $derivativeMap) {
            $imageIdMap = $this->importImages($summary, $fileMap, $derivativeMap);
            $this->importVariantLinks($summary, $imageIdMap);
        });

        return $summary;
    }

    /**
     * @param  array<int, string>  $fileMap  legacy shop_product_images.id => absolute path of a surviving original
     * @param  array<int, list<string>>  $derivativeMap  legacy shop_product_images.id => absolute paths of every legacy-generated copy
     * @return array<int, int> legacy shop_product_images.id => catalogue_images.id, for rows a file was found for
     */
    private function importImages(ImageImportSummary $summary, array $fileMap, array $derivativeMap): array
    {
        $productIdByLegacyId = CatalogueProduct::whereNotNull('legacy_id')->pluck('id', 'legacy_id');

        $imageIdMap = [];
        $removed = $this->removedLegacyIds();

        foreach ($this->legacy->images() as $row) {
            // P-52: a photo a human removed stays removed. Checked before any
            // file lookup, and counted with its id, never skipped silently.
            if ($removed->has((int) $row->id)) {
                $summary->imagesSkippedRemoved++;
                $summary->skippedRemovedLegacyIds[] = (int) $row->id;

                continue;
            }

            $productId = $productIdByLegacyId[(int) $row->product_id] ?? null;

            $legacySourcePath = $fileMap[(int) $row->id] ?? null;

            if ($legacySourcePath !== null) {
                $imageIdMap[(int) $row->id] = $this->importOriginalRow($summary, $row, $productId, $legacySourcePath);

                continue;
            }

            $candidates = $derivativeMap[(int) $row->id] ?? [];
            $selection = $this->selector->pickWidest($candidates);

            if ($selection === null) {
                $summary->imagesSkippedNoFile++;
                $summary->skippedNoFileLegacyIds[] = (int) $row->id;
                $summary->skippedNoFileReasons[(int) $row->id] = $this->selector->describeRejection($candidates);

                continue;
            }

            $imageIdMap[(int) $row->id] = $this->importDerivativeRow($summary, $row, $productId, $selection);
        }

        return $imageIdMap;
    }

    /**
     * @return \Illuminate\Support\Collection<int, int> legacy id => index, for `has()`
     */
    private function removedLegacyIds(): \Illuminate\Support\Collection
    {
        return CatalogueImageRemoval::where('source', ImageSource::Product->value)->pluck('legacy_id')->map(fn ($id) => (int) $id)->flip();
    }

    private function importOriginalRow(ImageImportSummary $summary, object $row, ?int $productId, string $legacySourcePath): int
    {
        $productId = $this->requireProductId($row, $productId);

        $destPath = "catalogue/{$productId}/".basename($legacySourcePath);
        $width = (int) $row->width > 0 ? (int) $row->width : null;
        $height = (int) $row->height > 0 ? (int) $row->height : null;

        return $this->storeImageRow(
            summary: $summary,
            row: $row,
            productId: $productId,
            destPath: $destPath,
            contentPath: $legacySourcePath,
            source: CatalogueImage::SOURCE_ORIGINAL,
            width: $width,
            height: $height,
            size: $row->size !== null ? (int) $row->size : null,
            ext: (string) ($row->ext ?? pathinfo($legacySourcePath, PATHINFO_EXTENSION)),
            originalFilename: (string) ($row->original_filename ?? basename($legacySourcePath)),
        );
    }

    private function importDerivativeRow(ImageImportSummary $summary, object $row, ?int $productId, LegacyDerivativeSelection $selection): int
    {
        $productId = $this->requireProductId($row, $productId);

        if ($selection->isAnimatedGif) {
            $summary->animatedGifLegacyIds[] = (int) $row->id;
        }

        // Prefixed with the legacy image id, same shape as the protected
        // originals' own `<id>.<filename>.<ext>` naming — the copy's own
        // filename (e.g. "prokat-palatka-alfa2.970.jpg") carries no image
        // id at all, so this is what keeps the destination path unique
        // and idempotent across runs.
        $destPath = "catalogue/{$productId}/{$row->id}.".basename($selection->path);

        return $this->storeImageRow(
            summary: $summary,
            row: $row,
            productId: $productId,
            destPath: $destPath,
            contentPath: $selection->path,
            source: CatalogueImage::SOURCE_DERIVATIVE,
            width: $selection->width,
            height: $selection->height,
            size: $selection->size,
            ext: $selection->ext,
            originalFilename: (string) ($row->original_filename ?? basename($selection->path)),
        );
    }

    private function requireProductId(object $row, ?int $productId): int
    {
        if ($productId === null) {
            // Every row here comes from a join against shop_prokat, so
            // this should not happen given today's data; guarded rather
            // than assumed, same reasoning as VariantImporter.
            throw new RuntimeException(
                "ImageImporter: shop_product_images.id={$row->id} belongs to legacy product ".
                "{$row->product_id}, which has no catalogue_products row. Run rental:catalogue:import first."
            );
        }

        return $productId;
    }

    private function storeImageRow(
        ImageImportSummary $summary,
        object $row,
        int $productId,
        string $destPath,
        string $contentPath,
        string $source,
        ?int $width,
        ?int $height,
        ?int $size,
        string $ext,
        string $originalFilename,
    ): int {
        if (! Storage::disk($this->disk)->exists($destPath)) {
            Storage::disk($this->disk)->put($destPath, file_get_contents($contentPath));
            $summary->filesCopied++;
        } else {
            $summary->filesAlreadyPresent++;
        }

        $image = CatalogueImage::updateOrCreate(
            ['legacy_id' => (int) $row->id],
            [
                'catalogue_product_id' => $productId,
                'path' => $destPath,
                'original_filename' => $originalFilename,
                'ext' => $ext,
                'width' => $width,
                'height' => $height,
                'size' => $size,
                'sort' => (int) $row->sort,
                'source' => $source,
            ],
        );

        $summary->imagesImported++;
        if ($source === CatalogueImage::SOURCE_ORIGINAL) {
            $summary->imagesImportedFromOriginal++;
        } else {
            $summary->imagesImportedFromDerivative++;
        }

        if ($this->allDerivativesExist($destPath, $width)) {
            $summary->imagesWithDerivativesAlreadyPresent++;
        } else {
            $written = $this->derivatives->generate($destPath, $this->disk);
            $summary->derivativesGenerated += count($written);
        }

        return $image->id;
    }

    /**
     * `true` whenever every applicable (width, format) file already exists
     * — but also, unavoidably, `true` when `applicableWidths()` returns no
     * widths at all: the `foreach` below never runs, so it falls through to
     * `return true` having checked nothing. Before E-09 that could only
     * happen for `width === null`, where "assume it fits" already meant
     * `applicableWidths()` returns the full `WIDTHS` list, so the loop body
     * always ran at least once — this vacuous case was unreachable in
     * practice. It explains a number nobody chased down until E-09: E-08's
     * first import run on dev printed "707 already had a full set" though
     * E-07 had only ever produced 706 originals with derivatives already on
     * disk. The 707th was `legacy_id = 2716` (80 px, narrower than every
     * configured width) — its `applicableWidths(80)` was `[]` *before*
     * E-09's fix below, so this method returned `true` for it vacuously,
     * with zero derivative files actually on disk, instead of correctly
     * generating (nothing to generate, since it needed zero widths) or at
     * least not being counted as "already present". E-09's change to
     * `ImageDerivativeService::applicableWidths()` (narrower-than-every-target
     * now yields `[$originalWidth]`, never `[]`) removes the vacuous case
     * entirely — the loop below now always runs for every row with a known
     * width, so this method's `true` is always earned by an actual
     * `Storage::exists()` check.
     */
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
        $removed = $this->removedLegacyIds();

        foreach ($this->legacy->variantImageLinks() as $row) {
            if ($removed->has((int) $row->image_id)) {
                // Its image was removed by a human (P-52): the link went with it.
                $summary->variantLinksSkippedRemoved++;

                continue;
            }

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
