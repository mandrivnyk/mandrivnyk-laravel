<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueEvent;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * P-662 (docs/tasks/P-662-clone-catalogue-product.md): "Створити на базі" —
 * a deep copy of a catalogue product as a DRAFT, so the owner adds a new model
 * from a similar one instead of from an empty form.
 *
 * Copied: the product row (category, type, short_name, video_url, rental
 * settings), every translation of every locale (kit and seo included), the
 * variants (condition, price, sort, and their own translations), the category
 * and tag pivots and the photos — each photo as an independent row with its OWN
 * files on disk, because `GalleryEditor::deleteImage()` removes files, and a
 * shared path would let one product delete the other's picture.
 *
 * Reset for the copy: not published; a new unique slug; every variant has an
 * empty article/barcode (the owner's own identifiers), stock 0 and is not
 * available; `main_variant_id` points at the COPIED main variant.
 *
 * The rental tariff and its tiers are copied too (P-663), as new rows without legacy_id.
 *
 * Not copied: fleet units, stock rows, supplier stock, legacy ids.
 * The source is only read, never written.
 */
class ProductCloner
{
    public function __construct(
        private readonly ImageDerivativeService $derivatives,
        private readonly string $disk = 'public',
    ) {}

    public function clone(CatalogueProduct $source): CatalogueProduct
    {
        $copiedFiles = [];

        try {
            return DB::transaction(function () use ($source, &$copiedFiles): CatalogueProduct {
                $source->loadMissing(['translations', 'variants.translations', 'categories', 'tags', 'images.variants', 'tariff.tiers']);

                $copy = CatalogueProduct::create([
                    'catalogue_category_id' => $source->catalogue_category_id,
                    'catalogue_product_type_id' => $source->catalogue_product_type_id,
                    'slug' => $this->uniqueSlug($source->slug),
                    'short_name' => $source->short_name,
                    'video_url' => $source->video_url,
                    'is_rentable' => $source->is_rentable,
                    'is_published' => false,
                    'min_rental_days' => $source->min_rental_days,
                    'servicing_days' => $source->servicing_days,
                    'tracks_units' => $source->tracks_units,
                    'fleet_capacity' => $source->fleet_capacity,
                    'deposit_amount' => $source->deposit_amount,
                ]);

                foreach ($source->translations as $translation) {
                    $copy->translations()->create($translation->only([
                        'locale', 'name', 'item_name', 'summary', 'description', 'kit', 'seo_title', 'seo_description',
                    ]));
                }

                $copy->categories()->attach($source->categories->mapWithKeys(
                    fn ($category) => [$category->id => ['sort' => $category->pivot->sort]]
                )->all());
                $copy->tags()->attach($source->tags->pluck('id')->all());

                /** @var array<int, CatalogueProductVariant> $variantMap source id => copy */
                $variantMap = [];
                foreach ($source->variants as $variant) {
                    $newVariant = CatalogueProductVariant::create([
                        'catalogue_product_id' => $copy->id,
                        'condition' => $variant->condition,
                        'article' => null,
                        'barcode' => null,
                        'price' => $variant->price,
                        'is_available' => false,
                        'stock' => 0,
                        'sort' => $variant->sort,
                    ]);
                    foreach ($variant->translations as $translation) {
                        $newVariant->translations()->create($translation->only(['locale', 'name']));
                    }
                    $variantMap[$variant->id] = $newVariant;
                }

                if ($source->main_variant_id !== null && isset($variantMap[$source->main_variant_id])) {
                    $copy->forceFill(['main_variant_id' => $variantMap[$source->main_variant_id]->id])->save();
                }

                foreach ($source->images as $image) {
                    $newImage = CatalogueImage::create([
                        'catalogue_product_id' => $copy->id,
                        'path' => '',
                        'original_filename' => $image->original_filename,
                        'ext' => $image->ext,
                        'width' => $image->width,
                        'height' => $image->height,
                        'size' => $image->size,
                        'sort' => $image->sort,
                        'source' => $image->source,
                    ]);
                    $newImage->path = $this->copyFiles($image, $newImage, $copy, $copiedFiles);
                    $newImage->save();

                    foreach ($image->variants as $linked) {
                        if (isset($variantMap[$linked->id])) {
                            $newImage->variants()->attach($variantMap[$linked->id]->id, ['sort' => $linked->pivot->sort]);
                        }
                    }
                }

                // P-663: the rental tariff with all its tiers, as separate rows (legacy_id stays null).
                if ($source->tariff !== null) {
                    $newTariff = RentalTariff::create([
                        'catalogue_product_id' => $copy->id,
                        'currency' => $source->tariff->currency,
                        'price_next' => $source->tariff->price_next,
                        'tier_count' => $source->tariff->tier_count,
                        'weekend_mode' => $source->tariff->weekend_mode,
                    ]);
                    foreach ($source->tariff->tiers as $tier) {
                        $newTariff->tiers()->create($tier->only(['day', 'price']));
                    }
                }

                CatalogueJournal::created(auth()->user(), CatalogueEvent::PRODUCT, $copy->id, CatalogueJournal::productTitle($copy));

                return $copy;
            });
        } catch (\Throwable $e) {
            foreach ($copiedFiles as $path) {
                Storage::disk($this->disk)->delete($path);
            }

            throw $e;
        }
    }

    private function uniqueSlug(string $base): string
    {
        $candidate = $base.'-kopiia';
        for ($n = 2; CatalogueProduct::where('slug', $candidate)->exists(); $n++) {
            $candidate = $base.'-kopiia-'.$n;
        }

        return $candidate;
    }

    /**
     * Copies the original and every derivative that exists under a path of the
     * new row's own; returns the new original path.
     *
     * @param  list<string>  $copiedFiles
     */
    private function copyFiles(CatalogueImage $from, CatalogueImage $to, CatalogueProduct $product, array &$copiedFiles): string
    {
        $newPath = "catalogue/{$product->id}/{$to->id}-".preg_replace('/^\d+-/', '', basename($from->path));
        $disk = Storage::disk($this->disk);

        $oldPaths = array_merge([$from->path], $this->derivatives->possibleDerivativePaths($from->path, $from->width));
        $newPaths = array_merge([$newPath], $this->derivatives->possibleDerivativePaths($newPath, $from->width));

        foreach ($oldPaths as $i => $old) {
            if ($old !== '' && $disk->exists($old)) {
                $disk->put($newPaths[$i], $disk->get($old));
                $copiedFiles[] = $newPaths[$i];
            }
        }

        return $newPath;
    }
}
