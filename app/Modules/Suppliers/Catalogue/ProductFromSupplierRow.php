<?php

namespace App\Modules\Suppliers\Catalogue;

use App\Modules\Rental\Catalogue\CatalogueJournal;
use App\Modules\Rental\Catalogue\CategoryMembership;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueEvent;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Suppliers\Enums\StockSyncItemStatus;
use App\Modules\Suppliers\Enums\StockSyncMatchKey;
use App\Modules\Suppliers\Matching\VariantIndex;
use App\Modules\Suppliers\Models\StockSyncItem;
use App\Modules\Suppliers\PriceList\MatchKey;
use App\Modules\Suppliers\PriceList\PriceProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * P-667 (docs/tasks/P-667-create-product-from-unmatched-row.md): one row of a price list that the
 * catalogue does not have yet, made into a DRAFT product - so a new thing is entered from the
 * supplier's own line instead of from an empty form.
 *
 * The load-bearing part is not the creation but WHICH COLUMN the identifier lands in. Matching has two
 * axes (P-488): the price list is read by `barcode` or by `vendor_code`, and the value is compared with
 * our `barcode` or our `article`. A product created with the article filled in while its supplier
 * matches on barcodes would come back «Немає в каталозі» on the very next run and invite a second copy
 * of itself. So the key goes into the column {@see VariantIndex::column()} names for THIS supplier, and
 * the other identifier of the row is kept beside it.
 *
 * The draft: not published, one translation (the default locale) with the supplier's own words,
 * one NEW variant carrying the identifiers, the price and the quantity of the row, and that variant
 * is the main one. The row of the run is not touched: it is a log of what the file said.
 */
class ProductFromSupplierRow
{
    /** The row in one line, for the window that asks to confirm it. */
    public static function summary(StockSyncItem $item): string
    {
        $words = fn (?string $value): string => trim((string) $value) === '' ? '—' : trim((string) $value);

        return 'Назва: '.$words($item->name)
            .' · Артикул: '.$words($item->vendor_code)
            .' · Штрихкод: '.$words($item->barcode)
            .' · Ціна: '.number_format((float) $item->price, 0, '', ' ').' грн'
            .' · Залишок: '.(int) $item->quantity;
    }

    /**
     * Why this row cannot become a product, in a sentence a person reads - or null when it can.
     *
     * The duplicate guard asks the MATCHER, not a `where` of its own (P-488's index with this
     * supplier's target): the question «чи зіставиться це наступного прогону» has exactly one correct
     * answer, and it is the one the next run will give. A row whose key is already in the catalogue is
     * therefore refused even when the run's own status still says «Немає в каталозі» - the catalogue
     * may have gained that variant after the run was made.
     */
    public function blocker(StockSyncItem $item): ?string
    {
        if ($item->status !== StockSyncItemStatus::Unmatched) {
            return 'Товар створюють лише з рядка «Немає в каталозі».';
        }

        $key = $this->key($item);
        if ($key === '') {
            return 'У рядка немає ідентифікатора, за яким зіставляють цього постачальника, — створений товар не зіставився б і наступного прогону.';
        }
        if (mb_strlen($key) > 64) {
            return 'Ідентифікатор довший за 64 символи — стільки тримає колонка варіанта.';
        }

        $found = $this->existing($item);

        return $found === null
            ? null
            : 'Такий ідентифікатор уже є в каталозі: «'.CatalogueJournal::productTitle($found->product).'». Другий товар із цього рядка не створено.';
    }

    /** The new variant that already carries this row's identifier, if the catalogue holds one. */
    public function existing(StockSyncItem $item): ?CatalogueProductVariant
    {
        $index = new VariantIndex(PriceProfile::of($item->supplier)->columns->matchTarget);
        $byKey = $index->match(MatchKey::normalize($this->key($item)));

        if ($byKey->variantId !== null) {
            return CatalogueProductVariant::with('product.translations')->find($byKey->variantId);
        }
        if ($byKey->variants !== []) {
            return CatalogueProductVariant::with('product.translations')->find($byKey->variants[0]['id']);
        }

        // The other identifier of the row is not what this supplier is matched by, but writing a second
        // variant under it would still be a duplicate in the catalogue's own terms.
        foreach (['article' => $item->vendor_code, 'barcode' => $item->barcode] as $column => $value) {
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }
            $found = CatalogueProductVariant::with('product.translations')
                ->where('condition', VariantCondition::New)
                ->where($column, $value)
                ->first();
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param  ?string  $reference  P-687: the supplier's raw description (the enricher's). It goes into
     *                              `supplier_description` ONLY - not into any translation's `description`,
     *                              whole or in part: it is the supplier's word and the draft stays unpublished.
     */
    public function create(StockSyncItem $item, CatalogueCategory $category, ?string $reference = null): CatalogueProduct
    {
        return DB::transaction(function () use ($item, $category, $reference): CatalogueProduct {
            $name = trim((string) $item->name);
            $key = $this->key($item);

            $product = CatalogueProduct::create([
                'catalogue_category_id' => $category->id,
                'slug' => $this->uniqueSlug($name, $key, (int) $item->id),
                'is_rentable' => true,
                'is_published' => false,
                // Not a number of the price list, and no sensible guess: every one of the 198 products of
                // the catalogue holds 0 (measured 16.12), so a draft starts there and the owner says
                // otherwise in the form.
                'servicing_days' => 0,
                'supplier_description' => ($reference = trim((string) $reference)) === '' ? null : $reference,
            ]);

            // ADR 0016: the canonical category is a pivot row as well, and `CategoryMembership` is what
            // keeps that true (and places the product after the ones already in the category).
            CategoryMembership::add($category, [$product->id]);

            if ($name !== '') {
                $product->translations()->create([
                    'locale' => (string) config('locales.default'),
                    'name' => $name,
                ]);
            }

            $quantity = max(0, (int) $item->quantity);
            $variant = CatalogueProductVariant::create([
                'catalogue_product_id' => $product->id,
                // The supplier sells a new thing; a used variant takes no part in the matching at all (P-488).
                'condition' => VariantCondition::New,
                'article' => $this->identifier($item, 'article', $key),
                'barcode' => $this->identifier($item, 'barcode', $key),
                'price' => $item->price,
                'is_available' => $quantity > 0,
                'stock' => $quantity,
                'sort' => 0,
            ]);
            $product->forceFill(['main_variant_id' => $variant->id])->save();

            CatalogueJournal::created(auth()->user(), CatalogueEvent::PRODUCT, $product->id, CatalogueJournal::productTitle($product));

            return $product->refresh();
        });
    }

    /**
     * The row's own spelling of the value the matching compares - from the field the profile READS
     * (`column_map.match`), not from the normalised `match_key`: the catalogue keeps what the file said,
     * and {@see MatchKey::normalize()} is applied on reading, by both sides.
     */
    private function key(StockSyncItem $item): string
    {
        $match = PriceProfile::of($item->supplier)->columns->match;
        $raw = trim((string) ($match === StockSyncMatchKey::Barcode ? $item->barcode : $item->vendor_code));

        return $raw !== '' ? $raw : trim((string) $item->match_key);
    }

    /**
     * What one of our two identifier columns gets. The column this supplier is matched BY takes the key,
     * whatever else the row holds; the other one takes its own field of the row, if there is one.
     */
    private function identifier(StockSyncItem $item, string $column, string $key): ?string
    {
        if ($column === (new VariantIndex(PriceProfile::of($item->supplier)->columns->matchTarget))->column()) {
            return $key;
        }
        $own = trim((string) ($column === 'barcode' ? $item->barcode : $item->vendor_code));

        return $own === '' ? null : mb_substr($own, 0, 64);
    }

    private function uniqueSlug(string $name, string $key, int $itemId): string
    {
        $base = Str::slug($name) ?: (Str::slug($key) ?: 'tovar-'.$itemId);
        $base = mb_substr($base, 0, 200);

        $candidate = $base;
        for ($n = 2; CatalogueProduct::where('slug', $candidate)->exists(); $n++) {
            $candidate = $base.'-'.$n;
        }

        return $candidate;
    }
}
