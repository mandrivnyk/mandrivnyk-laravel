<?php

namespace App\Modules\Orders\Etl;

use App\Modules\Rental\Enums\VariantCondition;
use Illuminate\Support\Facades\DB;

/**
 * P-472: THE rule that binds a legacy order line to OUR product and variant.
 * Both `OrderImporter` (writes the keys) and `OrderReconciler` (expects them)
 * call this class and nothing else, so the two cannot drift apart again.
 *
 * Both keys or neither: a product that exists next to a variant that does not
 * (or belongs elsewhere) would be half of a contradiction.
 *
 * The line is bound by its SKU (`sku_id`, P-468: the owner chose to trust the
 * article). The variant knows its own product, so the product is taken FROM
 * the variant, not from the line's `product_id`. What is still required:
 * the variant exists, and its product is one of ours with a legacy id.
 *
 * `product_id` only counts as a witness against the variant:
 *  - the product it names is not in our catalogue -> nothing to contradict,
 *    the article is believed (the five lines of order 108);
 *  - it is in our catalogue and is a DIFFERENT product than the variant's
 *    -> a real contradiction, both keys stay empty.
 */
final class OrderLineCatalogueLink
{
    /**
     * @param  array<int, int>  $productByLegacy  legacy product id => our product id
     * @param  array<int, array{id: int, product: int, condition?: string}>  $variantByLegacy  legacy sku id => our variant id, its product id and its condition
     */
    public function __construct(private readonly array $productByLegacy, private readonly array $variantByLegacy) {}

    /** Reads OUR catalogue tables; the one loader both callers use. */
    public static function fromCatalogue(): self
    {
        $products = DB::table('catalogue_products')->whereNotNull('legacy_id')->pluck('id', 'legacy_id')
            ->map(fn ($id) => (int) $id)->all();
        // aliases: both tables have `legacy_id` (CLAUDE.md, PDO collapses same-named columns)
        $variants = DB::table('catalogue_product_variants')->whereNotNull('legacy_id')
            ->select('id', 'legacy_id as variant_legacy_id', 'catalogue_product_id', 'condition')->get()
            ->mapWithKeys(fn ($v) => [(int) $v->variant_legacy_id => ['id' => (int) $v->id, 'product' => (int) $v->catalogue_product_id, 'condition' => (string) $v->condition]])->all();

        return new self($products, $variants);
    }

    /**
     * The condition of the variant a line is bound to, or null when it is bound to none (P-542: the role of the link).
     */
    public function conditionOf(object $item): ?VariantCondition
    {
        $keys = $this->keys($item);
        $condition = $keys['variant'] === null ? null : ($this->variantByLegacy[(int) $item->sku_id]['condition'] ?? null);

        return $condition === null ? null : VariantCondition::from($condition);
    }

    /** @return array{product: ?int, variant: ?int} */
    public function keys(object $item): array
    {
        $variant = $this->variantByLegacy[(int) $item->sku_id] ?? null;
        if ($variant === null || ! in_array($variant['product'], $this->productByLegacy, true)) {
            return ['product' => null, 'variant' => null];
        }

        $named = $this->productByLegacy[(int) $item->product_id] ?? null;
        if ($named !== null && $named !== $variant['product']) {
            return ['product' => null, 'variant' => null];
        }

        return ['product' => $variant['product'], 'variant' => $variant['id']];
    }

    public function isLinked(object $item): bool
    {
        return $this->keys($item)['variant'] !== null;
    }
}
