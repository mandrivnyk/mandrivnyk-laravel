<?php

namespace App\Modules\Rental\Models;

use App\Modules\Rental\Enums\VariantCondition;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use RuntimeException;

/**
 * docs/architecture/rental-schema.md, "Каталог".
 *
 * `slug` lives here rather than on the translation (ADR 0009: the address
 * is shared between locales).
 *
 * `catalogue_category_id` (exposed as `canonicalCategory()`) is the category
 * used for URLs and breadcrumbs, not the only one a product belongs to
 * (ADR 0016). `categories()` is the full many-to-many set, and the invariant
 * that the canonical category must be among them is enforced unconditionally
 * in `booted()`. That puts an ordering requirement on every writer: attach
 * the category, then set the canonical. `CatalogueImporter` does exactly
 * that; see its `importProducts()`.
 *
 * `category()` is kept as an alias of `canonicalCategory()` for the
 * existing Filament admin (CatalogueProductResource) — P-05 forbids touching
 * Filament, so the older name stays live rather than being renamed away.
 *
 * `price`, `used_price` and `article` are not columns (P-15,
 * docs/architecture/rental-schema.md "Що стає похідним"): they are
 * accessors derived from `variants()` every time they are read, never
 * written. See `price()`, `usedPrice()`, `article()` below.
 *
 * `video_url` (P-33, docs/tasks/P-33-product-video.md) is the one legacy
 * `shop_product.video_url` link, nullable, filled unconditionally by
 * `CatalogueImporter` on every run the same way `slug` is — there is no
 * `weight` column next to it; that card explains why.
 *
 * `main_variant_id` (P-34, docs/tasks/P-34-main-variant.md) is the variant
 * legacy names as the product's main one (`shop_product.sku_id`), filled by
 * `VariantImporter::importMainVariants()` — not `CatalogueImporter`, which
 * runs before variants exist. It does **not** feed `price()`/`usedPrice()`/
 * `article()` above: those stay on P-15's rule (minimum among `new`
 * variants) unconditionally — `CatalogueReconciler` only measures how often
 * the two disagree, it does not switch the rule.
 */
#[Fillable([
    'catalogue_category_id', 'catalogue_product_type_id', 'slug', 'video_url', 'status',
    'min_rental_days', 'max_quantity', 'servicing_days', 'deposit_amount',
    'main_variant_id', 'legacy_id',
])]
class CatalogueProduct extends Model
{
    /**
     * `EditRecord::fillForm()` (Filament) reads the edit form's initial
     * state from `$record->attributesToArray()`, which by default skips a
     * pure accessor with no backing column — without `$appends` the
     * derived `price`/`used_price`/`article` would render blank on the
     * edit screen even though the model computes them correctly everywhere
     * else (P-15, "форма показує похідні значення").
     *
     * @var list<string>
     */
    protected $appends = ['price', 'used_price', 'article'];

    protected function casts(): array
    {
        return [
            'deposit_amount' => 'decimal:2',
        ];
    }

    /**
     * The minimum price among `new`-condition variants, or `null` when
     * there is none — never `0` (P-15, "Готово, коли": "товар без нових
     * варіантів показує ціну нового порожньою, не нулем").
     *
     * Reads `variants` — eager-load it (`with('variants')`) on any query
     * that lists more than one product, or this issues one query per row
     * (P-15: "кількість запитів на рендер списку не залежить від кількості
     * товарів").
     */
    protected function price(): Attribute
    {
        return Attribute::make(get: fn () => $this->cheapestVariant(VariantCondition::New)?->price);
    }

    /**
     * The minimum price among `used`-condition (б/в) variants, or `null`.
     * The default deposit is derived from this (ADR 0014) when it is not
     * null, falling back to `price` otherwise.
     */
    protected function usedPrice(): Attribute
    {
        return Attribute::make(get: fn () => $this->cheapestVariant(VariantCondition::Used)?->price);
    }

    /**
     * The `article` of the variant `usedPrice()` is taken from — not an
     * independent value (P-15: "article того варіанта, з якого береться
     * ціна б/в"). `null` whenever there is no priced б/в variant, even if
     * one exists without a price or a new variant carries an article.
     */
    protected function article(): Attribute
    {
        return Attribute::make(get: fn () => $this->cheapestVariant(VariantCondition::Used)?->article);
    }

    /**
     * The variant of the given condition with the minimum price, first in
     * `variants()`'s own `sort`/`id` order among ties — same "minimum
     * price, first at that price in the order given" rule the legacy
     * `shopProkatPurchaseOfferPolicy`/`LegacyArticlePolicy` used to apply
     * over SKUs, now applied over variants instead. Variants without a
     * price are not candidates (docs/architecture/rental-schema.md: "15 із
     * 465 нових варіантів без ціни").
     */
    private function cheapestVariant(VariantCondition $condition): ?CatalogueProductVariant
    {
        return $this->variants
            ->filter(fn (CatalogueProductVariant $variant) => $variant->condition === $condition && $variant->price !== null)
            ->sortBy(fn (CatalogueProductVariant $variant) => (float) $variant->price)
            ->first();
    }

    protected static function booted(): void
    {
        static::saving(function (CatalogueProduct $product) {
            if ($product->catalogue_category_id === null || ! $product->exists) {
                // Nothing to police yet: a brand new row cannot have pivot
                // rows pointing at it (its id does not exist until this
                // save completes), so the only possible sequence is
                // create, then attach categories, then set the canonical.
                return;
            }

            $categories = $product->categories();

            if (! $categories->where('catalogue_categories.id', $product->catalogue_category_id)->exists()) {
                throw new RuntimeException(
                    "CatalogueProduct {$product->id}: canonical catalogue_category_id ({$product->catalogue_category_id}) ".
                    'must be among the product\'s categories() (ADR 0016).'
                );
            }
        });
    }

    /**
     * The canonical category: used for URLs and breadcrumbs. Must be one of
     * `categories()` when not null (ADR 0016, enforced in `booted()`).
     */
    public function canonicalCategory(): BelongsTo
    {
        return $this->belongsTo(CatalogueCategory::class, 'catalogue_category_id');
    }

    /**
     * Kept as an alias of `canonicalCategory()` — see the class docblock.
     */
    public function category(): BelongsTo
    {
        return $this->canonicalCategory();
    }

    /**
     * The full set of categories the product lies in, ordered by the
     * pivot's `sort` then by category id. `sort` belongs to the pair, not
     * to the product (docs/architecture/rental-schema.md).
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(CatalogueCategory::class, 'catalogue_category_product', 'catalogue_product_id', 'catalogue_category_id')
            ->withPivot('sort')
            ->orderBy('catalogue_category_product.sort')
            ->orderBy('catalogue_categories.id');
    }

    public function translations(): HasMany
    {
        return $this->hasMany(CatalogueProductTranslation::class);
    }

    /**
     * The product's variants, ordered by `sort` (the storefront switcher
     * order) then by id — docs/architecture/rental-schema.md, "Варіанти
     * товару" (P-14, ADR 0021).
     */
    public function variants(): HasMany
    {
        return $this->hasMany(CatalogueProductVariant::class)
            ->orderBy('sort')
            ->orderBy('id');
    }

    /**
     * The variant legacy names as this product's main one (P-34,
     * docs/tasks/P-34-main-variant.md) — `null` for the 4 products whose
     * legacy `shop_product.sku_id` is a dangling reference, plus the one
     * with no `sku_id` at all. Not used to derive `price()` above; see the
     * class docblock.
     */
    public function mainVariant(): BelongsTo
    {
        return $this->belongsTo(CatalogueProductVariant::class, 'main_variant_id');
    }

    /**
     * The product's gallery, ordered by `sort` then by id — the source
     * every variant's `displayImages()` fallback reads from
     * (docs/architecture/rental-schema.md, "Зображення товарів і варіантів",
     * P-16).
     */
    public function images(): HasMany
    {
        return $this->hasMany(CatalogueImage::class, 'catalogue_product_id')
            ->orderBy('sort')
            ->orderBy('id');
    }

    public function tariff(): HasOne
    {
        return $this->hasOne(RentalTariff::class);
    }

    public function fleetUnits(): HasMany
    {
        return $this->hasMany(FleetUnit::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(RentalBooking::class);
    }

    public function occupancies(): HasMany
    {
        return $this->hasMany(Occupancy::class);
    }

    /**
     * docs/tasks/P-31-attribute-schema.md, docs/decisions/0022-product-attributes.md:
     * the axis this product's characteristic set is drawn from. Nullable —
     * not every product need be typed.
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(CatalogueProductType::class, 'catalogue_product_type_id');
    }

    /**
     * This product's "product × characteristic × value" facts. Includes
     * rows scoped to a specific variant (`CatalogueAttributeValue::variant()`)
     * as well as ones that apply to the product as a whole.
     */
    public function attributeValues(): HasMany
    {
        return $this->hasMany(CatalogueAttributeValue::class);
    }
}
