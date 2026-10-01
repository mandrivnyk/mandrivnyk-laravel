<?php

namespace App\Modules\Rental\Images;

use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Enums\ImageSource;
use App\Modules\Rental\Models\CatalogueImageRemoval;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * docs/tasks/P-28-gallery-editing.md: the five hand-editing actions the
 * catalogue product's admin card exposes — upload, replace, remove, reorder,
 * assign/unassign to a variant. Everything `ImageImporter` does for a legacy
 * row (store the file, measure it from the real bytes, generate derivatives
 * the same `ImageDerivativeService` way, own one `catalogue_images` row) minus
 * anything that needs `shop_product_images` to exist — there is no legacy
 * row behind a hand-added or hand-replaced photo, so every row this class
 * writes or touches keeps `legacy_id === null`.
 *
 * That `NULL` is deliberate, not a gap: `ImageReconciler`'s counts and sums
 * are scoped to `whereNotNull('legacy_id')` (P-28, following the same
 * `reportUnowned()` pattern `CatalogueReconciler` already uses for
 * hand-made categories, E-03) specifically so a row this class produced is
 * counted and named, never mistaken for a discrepancy the ETL introduced.
 *
 * `source` (E-08, docs/architecture/rental-schema.md "Зображення товарів і
 * варіантів"): a hand-uploaded or hand-replaced file is always `original` —
 * there is no legacy-generated copy to fall back to for a row the ETL never
 * saw, and the card's own "Рішення, ухвалені наперед" is explicit that a
 * `derivative` row loses that label the moment `replaceImage()` puts a real
 * file behind it again ("Інакше позначка «копія» переживе виправлення й
 * буде брехати").
 *
 * `deleteImage()` removes the row and every file of it from disk (P-48); only
 * deleting a whole product leaves files behind (P-16) — see its docblock.
 */
class GalleryEditor
{
    public function __construct(
        private readonly ImageDerivativeService $derivatives,
        private readonly string $disk = 'public',
    ) {}

    /**
     * Appends one new file to the end of the product's own gallery order.
     */
    public function addImage(CatalogueProduct $product, UploadedFile $file): CatalogueImage
    {
        $nextSort = ((int) $product->images()->max('sort')) + 1;

        $image = CatalogueImage::create([
            'catalogue_product_id' => $product->id,
            'path' => '',
            'original_filename' => $file->getClientOriginalName(),
            'ext' => $this->extension($file),
            'sort' => $nextSort,
            'source' => CatalogueImage::SOURCE_ORIGINAL,
        ]);

        $this->storeAndMeasure($image, $file);

        return $image;
    }

    /**
     * Replaces the file a row points at, keeping the row itself — its id,
     * its `catalogue_product_id`, its `sort`, and every `catalogue_variant_image`
     * link the row already carried (the card's own words: "зберігши його
     * місце в галереї й привʼязки до варіантів"). The old file and its
     * derivatives are left on disk, unreferenced from this row onward — the
     * same "state it, don't silently delete it" choice `ImageImporter`
     * already makes when an original resurfaces for a `derivative` row (see
     * that class's own docblock).
     */
    public function replaceImage(CatalogueImage $image, UploadedFile $file): CatalogueImage
    {
        $image->fill([
            'original_filename' => $file->getClientOriginalName(),
            'ext' => $this->extension($file),
            'source' => CatalogueImage::SOURCE_ORIGINAL,
        ]);

        $this->storeAndMeasure($image, $file);

        return $image;
    }

    /**
     * P-48 (owner's decision 2026-10-01): removing one photo is complete —
     * the row goes (and, transitively, its `catalogue_variant_image` links)
     * and so does every file of it on disk, the original and each derivative.
     * A row that came from legacy (`legacy_id` set) also leaves a
     * `catalogue_image_removals` record (P-52/P-53) in the same transaction as
     * the delete: that record, not the state of the disk, is what
     * `ImageImporter` and `ImageReconciler` read to tell a deliberate removal
     * from a loss. `removed_by` is the signed-in user (`Auth::id()`: the
     * Filament action runs inside the panel's session) and `null` when there
     * is none (console, queue; ADR 0013). A hand-made row (`legacy_id` null)
     * leaves no record: the importer never creates it, so there is nothing to
     * keep it from.
     *
     * Only this method: deleting a whole *product* still leaves files behind
     * (P-16, pinned by `CatalogueProductDeletionTest`) and does not pass
     * through here.
     *
     * Nothing foreign is touched: only paths derived from this row's own
     * `path` are candidates, and any path another `catalogue_images` row
     * references (e.g. an original named like `photo-400.jpg` next to
     * `photo.jpg`'s own 400px derivative) is skipped.
     */
    public function deleteImage(CatalogueImage $image): void
    {
        $candidates = array_merge(
            [$image->path],
            $this->derivatives->possibleDerivativePaths($image->path, $image->width),
        );

        $referencedElsewhere = CatalogueImage::where('id', '!=', $image->id)
            ->whereIn('path', $candidates)
            ->pluck('path')
            ->all();

        DB::transaction(function () use ($image): void {
            if ($image->legacy_id !== null) {
                CatalogueImageRemoval::firstOrCreate(
                    ['source' => ImageSource::Product, 'legacy_id' => $image->legacy_id],
                    ['removed_at' => now(), 'removed_by' => Auth::id()],
                );
            }

            $image->delete();
        });

        $disk = Storage::disk($this->disk);
        foreach (array_diff($candidates, $referencedElsewhere) as $path) {
            if ($path !== '' && $disk->exists($path)) {
                $disk->delete($path);
            }
        }
    }

    /**
     * Rewrites `sort` for every id in `$orderedImageIds`, in the order
     * given — `0, 1, 2, ...`. Ids that do not belong to `$product` are
     * skipped rather than trusted: `$orderedImageIds` comes from the
     * browser (a drag-and-drop gesture reported back over the wire), and a
     * stale or tampered list must not move a row belonging to a different
     * product.
     *
     * @param  list<int>  $orderedImageIds
     */
    public function reorderImages(CatalogueProduct $product, array $orderedImageIds): void
    {
        $ownedIds = $product->images()->pluck('id')->all();

        DB::transaction(function () use ($orderedImageIds, $ownedIds): void {
            foreach ($orderedImageIds as $index => $imageId) {
                if (! in_array($imageId, $ownedIds, true)) {
                    continue;
                }

                CatalogueImage::where('id', $imageId)->update(['sort' => $index]);
            }
        });
    }

    /**
     * The full set of variants this image is picked into, replaced in one
     * step — checking a variant assigns it, unchecking one unassigns it
     * (the card's "призначити ... й зняти призначення" is one screen, not
     * two separate actions). `$variantIds` not belonging to `$product` are
     * dropped rather than trusted, same reasoning as `reorderImages()`.
     *
     * @param  list<int>  $variantIds
     */
    public function syncVariantAssignments(CatalogueProduct $product, CatalogueImage $image, array $variantIds): void
    {
        $ownedVariantIds = $product->variants()->pluck('id')->all();
        $allowed = array_values(array_intersect($variantIds, $ownedVariantIds));

        $image->variants()->sync($allowed);
    }

    private function extension(UploadedFile $file): string
    {
        return strtolower($file->getClientOriginalExtension() ?: ($file->extension() ?: 'jpg'));
    }

    /**
     * Stores the uploaded file's real bytes under a name unique to this
     * row (`{id}-{slug}.{ext}`, the same "prefix with an id that cannot
     * collide" idea `ImageImporter` uses for its own derivative-sourced
     * rows), measures the real file rather than trusting the upload's
     * declared size, and (re)generates every applicable derivative —
     * `ImageDerivativeService::generate()`, the same widths and formats
     * `ImageImporter` uses for a legacy row.
     */
    private function storeAndMeasure(CatalogueImage $image, UploadedFile $file): void
    {
        $extension = $this->extension($file);
        $slug = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'photo';
        $path = "catalogue/{$image->catalogue_product_id}/{$image->id}-{$slug}.{$extension}";

        Storage::disk($this->disk)->put($path, file_get_contents($file->getRealPath()));

        $dimensions = @getimagesize($file->getRealPath());

        $image->fill([
            'path' => $path,
            'ext' => $extension,
            'width' => $dimensions !== false ? (int) $dimensions[0] : null,
            'height' => $dimensions !== false ? (int) $dimensions[1] : null,
            'size' => Storage::disk($this->disk)->size($path),
        ])->save();

        $this->derivatives->generate($path, $this->disk);
    }
}
