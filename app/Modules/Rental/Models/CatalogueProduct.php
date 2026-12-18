<?php

namespace App\Modules\Rental\Models;

use App\Modules\Orders\Actions\OrderLineParser;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Sites\Support\SocialCard;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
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
 * P-36 (docs/tasks/P-36-price-from-used-variant.md), ADR 0023
 * (docs/decisions/0023-product-price-on-rental-site.md): `price()` no
 * longer means "cheapest new variant" (that was P-15's own guess, made
 * before anyone had checked how the storefront actually shows a price).
 * The rule now is the owner's: **the product's б/в (used) variant's price
 * when it has one, otherwise the first `new` variant by `sort`.** Among
 * several `used` variants (measured 2026-09-28: 13 of 201 products carry
 * more than one), all had equal prices, so "first `used` variant in
 * `variants()`'s own `sort`/id order" is both the tie-break and, in the
 * common single-`used` case, the whole rule. `usedPrice()` is that same
 * variant's price read a second time under the old name — see its
 * docblock for why it is not simply removed in this card.
 *
 * `video_url` (P-33, docs/tasks/P-33-product-video.md) is the one legacy
 * `shop_product.video_url` link, nullable, filled unconditionally by
 * `CatalogueImporter` on every run the same way `slug` is — there is no
 * `weight` column next to it; that card explains why.
 *
 * `main_variant_id` (P-34, docs/tasks/P-34-main-variant.md) is the variant
 * legacy names as the product's main one (`shop_product.sku_id`), filled by
 * `VariantImporter::importMainVariants()` — not `CatalogueImporter`, which
 * runs before variants exist. Since P-76 it feeds `article()` (through
 * `mainVariant()`), and only that. It does **not** feed `price()`/
 * `usedPrice()`: those follow the ADR 0023 rule above unconditionally —
 * `CatalogueReconciler` only measures how often the main variant's price
 * and the ADR 0023 price disagree, it does not switch the rule.
 *
 * **Price and article deliberately look at different variants** (P-76,
 * owner's decision of 2026-10-02). Price is the current business rule
 * (ADR 0023: б/в, else first new); the article is the fact legacy showed
 * (the main SKU's). Do not "reconcile" the two: the earlier idea that the
 * article follows the price was cancelled by the owner.
 */
#[Fillable([
    'catalogue_category_id', 'catalogue_product_type_id', 'slug', 'short_name', 'video_url',
    'is_rentable', 'is_published',
    'min_rental_days', 'servicing_days', 'tracks_units', 'fleet_capacity', 'deposit_amount',
    'main_variant_id', 'supplier_description', 'legacy_id',
])]
class CatalogueProduct extends Model
{
    /**
     * `EditRecord::fillForm()` (Filament) reads the edit form's initial
     * state from `$record->attributesToArray()`, which by default skips a
     * pure accessor with no backing column — without `$appends` the
     * derived `price`/`article` would render blank on the
     * edit screen even though the model computes them correctly everywhere
     * else (P-15, "форма показує похідні значення").
     *
     * @var list<string>
     */
    protected $appends = ['price', 'article'];

    protected function casts(): array
    {
        return [
            'deposit_amount' => 'decimal:2',
            'is_rentable' => 'boolean',
            'is_published' => 'boolean',
            'tracks_units' => 'boolean',
        ];
    }

    /**
     * ADR 0023 (docs/decisions/0023-product-price-on-rental-site.md): the
     * price of the product's б/в (used) variant when it has one — even if
     * that variant's own `price` is `null` (measured 2026-09-28: 4 of 183
     * products with a б/в variant have exactly one, unpriced; this is the
     * most literal reading of the ADR's "ціна товару — це ціна її б/в
     * варіанта", not a fallback trigger — see the class docblock's P-36
     * paragraph). Only when the product has **no** б/в variant at all does
     * it fall back to the first `new` variant by `sort`. `null` when
     * neither exists.
     *
     * Reads `variants` — eager-load it (`with('variants')`) on any query
     * that lists more than one product, or this issues one query per row
     * (P-15: "кількість запитів на рендер списку не залежить від кількості
     * товарів").
     *
     * P-76: this reads the б/в-else-first-new variant, while `article()`
     * reads `mainVariant()`. They differ on purpose — do not align them.
     */
    protected function price(): Attribute
    {
        return Attribute::make(get: fn () => $this->priceVariant()?->price);
    }

    /**
     * P-163: an unavailable variant gives no price. Legacy skipped such SKUs
     * when picking a price (`shopProkatPurchaseOfferPolicy::usedPriceFromSkus`,
     * line 35: `empty($sku['available']) -> continue`), and the ETL carries
     * the same filter (`LegacyUsedPricePolicy::usedCandidates()`). It is a
     * rule about *price selection* only; whether a variant is б/в
     * (`condition`) does not depend on availability. The filter lives in
     * four places that must agree, and `PriceVariantAvailabilityTest` fails
     * when any one of them drifts: `usedVariant()`, `firstNewVariant()`,
     * `priceSortSubquery()` and `ProductDeposit::price()`. An unavailable
     * б/в variant is skipped, so the product falls back to its first
     * available new variant, exactly as legacy fell back to the product price.
     *
     * P-64: the variant ADR 0023 takes the product's price from — the б/в
     * one, else the first new one by `sort`/id; `null` when there is
     * neither. `price()` reads it, and so does the admin's note on what a
     * variant change will do to the price, so the rule has one home.
     */
    public function priceVariant(): ?CatalogueProductVariant
    {
        return $this->usedVariant() ?? $this->firstNewVariant();
    }

    /**
     * P-37: the ADR 0023 rule for `price()` above, as one correlated
     * subquery, for `ORDER BY` in the admin lists (the accessor cannot be
     * sorted on — it is not a column).
     *
     * Same rule, same tie-breaks: among the product's `used` and `new`
     * variants, `used` ones go first (`condition = 'used'` DESC), then
     * `sort`, then `id` — the very order `variants()` reads in — and the
     * first row's `price` is taken. It picks the row *before* looking at
     * its price, so a lone unpriced б/в variant yields `NULL` here exactly
     * as the accessor yields `null` (it does not fall through to a new
     * variant, and it is not turned into 0). A cheaper first new variant
     * does not matter either: this is not `MIN(price)`.
     */
    public static function priceSortSubquery(): Builder
    {
        return CatalogueProductVariant::query()
            ->select('price')
            ->whereColumn('catalogue_product_variants.catalogue_product_id', 'catalogue_products.id')
            ->where('is_available', true)
            ->whereIn('condition', [VariantCondition::Used->value, VariantCondition::New->value])
            ->orderByRaw('(`condition` = ?) desc', [VariantCondition::Used->value])
            ->orderBy('sort')
            ->orderBy('id')
            ->limit(1);
    }

    /**
     * The б/в variant's price under its old, separate name — since P-36 /
     * ADR 0023 this is, whenever a б/в variant exists, the exact same
     * value `price()` above returns (the "one value shown twice under two
     * names" the ADR calls out). After P-37 it has no reader on any screen
     * — not in the lists, not in the form, not in `$appends` — and that is
     * not a reason to remove it: the owner's call of 2026-09-30 is that
     * б/в is a value of its own, kept because it is one, not because a
     * consumer may turn up for it. The question "does anything read this"
     * is settled and not to be reopened. Where a person sees the б/в price
     * is the variants block on the product card, as the variant's own row
     * — not a second money column beside the product's price.
     */
    protected function usedPrice(): Attribute
    {
        return Attribute::make(get: fn () => $this->usedVariant()?->price);
    }

    /**
     * The `article` of the product's main variant (`mainVariant()`) — what
     * legacy showed (P-76). `null` when that variant has no article, and
     * that is the answer: no other variant's article is substituted (legacy
     * `shop_product` has no `sku` column of its own, only `sku_id`, so its
     * admin showed empty there too). `null` as well when there are no
     * variants at all.
     *
     * Not the variant `price()` reads — that difference is intentional, see
     * the class docblock.
     */
    protected function article(): Attribute
    {
        return Attribute::make(get: fn () => $this->mainVariant()?->article);
    }

    /**
     * The product's б/в (used) variant — first in `variants()`'s own
     * `sort`/id order, which is also the tie-break among the 13 products
     * measured 2026-09-28 to have more than one (all had equal prices
     * across their б/в variants, so "first by sort" never has to choose
     * between different values). `null` when the product has no б/в
     * variant at all.
     */
    private function usedVariant(): ?CatalogueProductVariant
    {
        return $this->variants->first(
            fn (CatalogueProductVariant $variant) => $variant->is_available && $variant->condition === VariantCondition::Used
        );
    }

    /**
     * The product's first `new`-condition variant by `sort`/id order — the
     * ADR 0023 fallback used only when the product has no б/в variant at
     * all (docs/architecture/rental-schema.md: "15 із 465 нових варіантів
     * без ціни", so this can still be `null`-priced itself).
     */
    private function firstNewVariant(): ?CatalogueProductVariant
    {
        return $this->variants->first(
            fn (CatalogueProductVariant $variant) => $variant->is_available && $variant->condition === VariantCondition::New
        );
    }

    /**
     * P-107: how many of the model the shop has, from the one source the mode names.
     * Tracked: the units that are not written off, `null` when no unit is entered yet.
     * Counted: the capacity a person entered, `null` while it is unknown. `null` is
     * "unknown", never 0: zero would say "we have none".
     */
    public function capacity(): ?int
    {
        if ($this->tracks_units) {
            $row = $this->fleetUnits()
                ->selectRaw('count(*) as total, coalesce(sum(status != ?), 0) as available', ['written_off'])->first();

            return (int) $row->total === 0 ? null : (int) $row->available;
        }

        return $this->fleet_capacity === null ? null : (int) $this->fleet_capacity;
    }

    protected static function booted(): void
    {
        // P-107: exactly one of "units" and "capacity" is filled. A tracked model keeps
        // `fleet_capacity` NULL (it is derived), and a counted model has no units.
        // A mode change that would leave both filled is refused, not resolved: what
        // happens to the entered capacity or the entered units is the owner's call.
        static::saving(function (CatalogueProduct $product) {
            if ($product->tracks_units && $product->fleet_capacity !== null) {
                throw new RuntimeException(
                    "CatalogueProduct {$product->id}: a model tracked unit by unit has no entered capacity (P-107); "
                    .'clear fleet_capacity before switching to tracking.'
                );
            }

            if ($product->exists && ! $product->tracks_units && $product->isDirty('tracks_units')
                && $product->fleetUnits()->exists()) {
                throw new RuntimeException(
                    "CatalogueProduct {$product->id}: cannot stop tracking while units exist (P-107); what happens to them is the owner's decision."
                );
            }
        });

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

    /**
     * P-92: tags carried over from legacy `shop_product_tags`. A product
     * without tags has no rows here, not an empty one.
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(CatalogueTag::class, 'catalogue_product_tag', 'catalogue_product_id', 'catalogue_tag_id');
    }

    public function translations(): HasMany
    {
        return $this->hasMany(CatalogueProductTranslation::class);
    }

    /**
     * P-448: the name of the THING (`item_name`), as against `name`, the rental name of the page ("Оренда чохла ...",
     * "... на прокат ..."). Production prints it in `og:title`, and a sale line reads it.
     *
     * The page's language first, then the other of ru/uk: production does the same when uk has no plain name (one page
     * in 151 measured, 2026-10-24: the ru name is printed). `$locale` null: ru, then uk, as an order a manager types.
     * Whitespace is collapsed, as for the page's name.
     *
     * **`null` when the product has no plain name in either language** (made by hand, without `legacy_id`, or a name
     * legacy leaves blank). This method does not pick a stand-in: the caller names its own, so that the old rental name
     * is never put in silently - {@see SocialCard} falls back to the page's name,
     * {@see OrderLineParser::itemNameSnapshot()} to the old line name.
     */
    public function itemName(?string $locale = null): ?string
    {
        $this->loadMissing('translations');

        $order = in_array($locale, ['ru', 'uk'], true) ? [$locale, $locale === 'uk' ? 'ru' : 'uk'] : ['ru', 'uk'];

        foreach ($order as $code) {
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) $this->translations->firstWhere('locale', $code)?->item_name));
            if ($name !== '') {
                return $name;
            }
        }

        return null;
    }

    /**
     * P-448: the `og:title` of the product's card, by the rule of production (`shopFrontendProduct::getMetafields`): the
     * product's own `meta_title` when it has one (`seo_title`, 4 products of 484), else the name of the thing
     * ({@see self::itemName()}). A uk page takes the uk `meta_title` and, when uk has none, the ru one - that is what
     * production prints (Babyweavers: the ru title on the uk page); a ru page takes the ru one only. `null` when
     * there is neither; the caller names the stand-in.
     */
    public function shareTitle(string $locale): ?string
    {
        $this->loadMissing('translations');

        foreach ($locale === 'uk' ? ['uk', 'ru'] : ['ru'] as $code) {
            $title = trim((string) $this->translations->firstWhere('locale', $code)?->seo_title);
            if ($title !== '') {
                return $title;
            }
        }

        return $this->itemName($locale);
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
     * The product's main variant (P-76). `main_variant_id` — what legacy
     * named (P-34) — wins whenever it is set and still among the product's
     * variants. Only when it is empty, i.e. legacy said nothing (2 of 190
     * products measured 2026-10-03, plus everything a person creates), does
     * the fallback answer: the first variant by `sort`, id — the order a
     * person controls (P-64: a new variant goes last). The fallback never
     * overrides legacy. `null` when the product has no variants.
     *
     * Reads `variants`; eager-load it on lists.
     */
    public function mainVariant(): ?CatalogueProductVariant
    {
        if ($this->main_variant_id !== null) {
            $linked = $this->variants->firstWhere('id', $this->main_variant_id);

            if ($linked !== null) {
                return $linked;
            }
        }

        return $this->variants->first();
    }

    /**
     * The raw P-34 link, as the relation: the variant `main_variant_id`
     * points at, `null` for the 4 products whose legacy `sku_id` dangles
     * plus the one with none. Data only; `mainVariant()` is the derived one.
     */
    public function legacyMainVariant(): BelongsTo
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

    /**
     * P-541: the used rows alone - the specimens a park unit can name. Its own relation so a list that shows
     * the label of every row's variant loads them ONCE for the page instead of once per row (ADR 0023).
     */
    public function usedVariants(): HasMany
    {
        return $this->variants()->where('condition', VariantCondition::Used->value);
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
