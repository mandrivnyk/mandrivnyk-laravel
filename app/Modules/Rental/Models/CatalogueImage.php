<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * docs/architecture/rental-schema.md, "Зображення товарів і варіантів" (P-16).
 *
 * A file belongs to a product's gallery (`product()`), not to any one
 * variant — variants borrow a subset of it via `catalogue_variant_image`
 * (`variants()`). No `alt` column: the card is explicit that legacy's
 * equivalent (`shop_product_images.description`) is `NULL` on every row,
 * so `alt` text is composed from the product/variant's own bilingual name
 * at render time (`<x-catalogue.picture>`) instead of being stored a third
 * time here.
 *
 * Deleting a `CatalogueProduct` cascades to its `catalogue_images` rows at
 * the database level (and, transitively, their `catalogue_variant_image`
 * rows) — but **not** to the files on disk. The task card explicitly allows
 * this choice as long as it is stated rather than left a silent leak
 * ("Готово, коли": "видалення товару прибирає ... і файли — або не
 * прибирає файли, але тоді скажи це явно"). This card does not add a
 * `deleting` hook to remove `path` and its derivatives; a cleanup pass for
 * orphaned files, if wanted, is a separate command outside this card's
 * scope (see the port report's open questions).
 *
 * `source` (E-08, docs/tasks/E-08-images-from-derivatives.md) — `original`
 * when `path` was copied from `wa-data/protected` (the legacy original
 * file), `derivative` when no original survived and the file was instead
 * taken from the widest legacy-generated copy under
 * `wa-data/public/.../images/<id>/`. Not an enum column: two known values
 * today, plain `varchar` NOT NULL default `original` per the card's own
 * wording.
 */
#[Fillable([
    'catalogue_product_id', 'path', 'original_filename', 'ext',
    'width', 'height', 'size', 'sort', 'legacy_id', 'source',
])]
class CatalogueImage extends Model
{
    /** `source` column value when `path` is a copy of the legacy original file. */
    public const SOURCE_ORIGINAL = 'original';

    /** `source` column value when `path` came from a legacy-generated copy — no original survives. */
    public const SOURCE_DERIVATIVE = 'derivative';

    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'size' => 'integer',
            'sort' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CatalogueProduct::class, 'catalogue_product_id');
    }

    /**
     * Every variant that has explicitly picked this image into its own
     * subset — not every variant of the owning product (most variants pick
     * none and fall back to the product's gallery, see
     * `CatalogueProductVariant::displayImages()`).
     */
    public function variants(): BelongsToMany
    {
        return $this->belongsToMany(CatalogueProductVariant::class, 'catalogue_variant_image', 'catalogue_image_id', 'catalogue_product_variant_id')
            ->withPivot('sort')
            ->orderBy('catalogue_variant_image.sort')
            ->orderBy('catalogue_product_variants.id');
    }
}
