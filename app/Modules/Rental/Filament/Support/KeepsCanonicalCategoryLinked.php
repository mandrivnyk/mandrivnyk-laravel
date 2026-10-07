<?php

namespace App\Modules\Rental\Filament\Support;

use App\Modules\Rental\Catalogue\CategoryMembership;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * P-129: the product screen is the one writer of `catalogue_category_id` besides the ETL, and
 * ADR 0016 says that category must be among the product's `categories()` (the pivot).
 * `CatalogueProduct::booted()` polices that only for a row that already exists, so a created
 * product used to land without its pivot row and broke on its first edit.
 *
 * The link goes through `CategoryMembership::add()` (attach of one pair, never `sync()`: see its
 * docblock). Each handler runs in one transaction with the save, so a refused save does not leave
 * a half-made link behind. Extra categories are never touched here: the screen sets the canonical
 * one only, the rest is the mass actions' business (P-09). An empty category is a normal state.
 */
trait KeepsCanonicalCategoryLinked
{
    /**
     * Create: the new row is saved first (the invariant skips a row without an id), then linked.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data): Model {
            $record = parent::handleRecordCreation($data);

            $this->linkCanonicalCategory($record);

            return $record;
        });
    }

    /**
     * Edit: the link must exist BEFORE the save, because the `saving` guard checks the pivot.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): Model {
            $categoryId = $data['catalogue_category_id'] ?? null;

            if ($categoryId !== null && ($category = CatalogueCategory::find($categoryId)) !== null) {
                CategoryMembership::add($category, [$record->id]);
            }

            return parent::handleRecordUpdate($record, $data);
        });
    }

    private function linkCanonicalCategory(CatalogueProduct $product): void
    {
        if ($product->catalogue_category_id === null) {
            return;
        }

        $category = CatalogueCategory::find($product->catalogue_category_id);

        if ($category !== null) {
            CategoryMembership::add($category, [$product->id]);
        }
    }
}
