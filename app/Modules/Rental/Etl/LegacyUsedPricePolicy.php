<?php

namespace App\Modules\Rental\Etl;

/**
 * Port of `shopProkatPurchaseOfferPolicy::usedPriceFromSkus()`
 * (`../legacy/prokat/wa-apps/shop/plugins/prokat/lib/classes/shopProkatPurchaseOfferPolicy.class.php`),
 * ported 1:1 per CLAUDE.md — same regex, same "minimum among the SKUs
 * marked б/у" rule (docs/tasks/E-02-rental-prices-etl.md).
 *
 * Legacy source, quoted verbatim:
 *
 *   public static function usedPriceFromSkus(array $skus, $price_field = 'price')
 *   {
 *       $prices = array();
 *       foreach ($skus as $sku) {
 *           if (!is_array($sku) || (array_key_exists('available', $sku) && empty($sku['available']))) {
 *               continue;
 *           }
 *           $label = trim((isset($sku['name']) ? $sku['name'] : '').' '.(isset($sku['sku']) ? $sku['sku'] : ''));
 *           if ($label === '' || !preg_match('/(?:^|[^\p{L}\p{N}])(?:б\s*[\/\\.\-]?\s*[ув]|вживан\p{L}*|used)(?=$|[^\p{L}\p{N}])/iu', $label)) {
 *               continue;
 *           }
 *           $price = isset($sku[$price_field])
 *               ? (float) $sku[$price_field]
 *               : (isset($sku['price']) ? (float) $sku['price'] : 0.0);
 *           if ($price > 0) {
 *               $prices[] = $price;
 *           }
 *       }
 *       return $prices ? min($prices) : 0.0;
 *   }
 *
 * One difference from the legacy return value, and only one: legacy returns
 * `0.0` for "no б/у SKU found"; this port returns `null`. That is not a
 * regex change, it is the ADR 0014 sentinel swap already decided for
 * `catalogue_products` — `0` means "free", `NULL` means "no such price"
 * (docs/architecture/rental-schema.md, migration `2026_09_23_000003`).
 * The matching rule itself — the regex, the availability filter, the
 * "minimum, not first match" pick — is unchanged.
 */
class LegacyUsedPricePolicy
{
    /**
     * `б/у` and `б/в` in every shape the legacy accepts — `б.у`, `б у`,
     * `б.в`, `б в` — plus `вживан…` with any suffix and `used`. The two
     * letters in `[ув]` are deliberate, not a slip: `б/в` (бувший у
     * вжитку) and `б/у` are the same abbreviation, so both must match.
     * Each alternative is bounded by a `[^\p{L}\p{N}]` look-around so it
     * does not match inside a longer word; case-insensitive, Unicode.
     */
    private const PATTERN = '/(?:^|[^\p{L}\p{N}])(?:б\s*[\/\\.\-]?\s*[ув]|вживан\p{L}*|used)(?=$|[^\p{L}\p{N}])/iu';

    /**
     * The regex alone, with no availability or price filtering — E-06
     * (docs/tasks/E-06-product-variants-etl.md), for
     * `catalogue_product_variants.condition`.
     *
     * Deliberately **not** `usedCandidates()` or `usedPrice()`: both of
     * those apply the availability filter, and that filter encodes a rule
     * about *price selection* ("an unavailable SKU cannot give a price"),
     * not about *classification*. A б/в-marked SKU that got temporarily
     * pulled from sale is still a б/в SKU; inheriting the availability
     * filter here would silently reclassify it as `new` the moment
     * `available` flips to 0. Today's legacy data has zero unavailable
     * rental SKUs (measured 2026-09-25), so the two readings agree on live
     * data — which is exactly why this needs a fixture test, not a live
     * one, to catch a regression (E-06, "Готово, коли").
     */
    public static function matchesUsedLabel(?string $name, ?string $code): bool
    {
        $label = trim(((string) $name).' '.((string) $code));

        return $label !== '' && (bool) preg_match(self::PATTERN, $label);
    }

    /**
     * @param  iterable<object{name?: mixed, sku?: mixed, price?: mixed, available?: mixed}>  $skus
     */
    public static function usedPrice(iterable $skus): ?float
    {
        $candidates = self::usedCandidates($skus);

        return $candidates === [] ? null : min(array_map(fn ($sku) => (float) $sku->price, $candidates));
    }

    /**
     * The SKU rows this policy treats as "б/в": available, labeled per
     * `PATTERN`, priced above zero — the exact filter `usedPrice()` applies,
     * exposed separately so another rule can identify *which* SKU a price
     * came from, not just the minimum price itself. E-04's caller
     * (`LegacyArticlePolicy`, `catalogue_products.article`) is gone with
     * P-15 (docs/tasks/P-15-derived-prices.md) — `usedPrice()` and this
     * method are currently unused by any importer or reconciler, kept
     * because removing them is outside P-15's stated scope ("Що стає
     * мертвим" names only `LegacyArticlePolicy`/`ArticleResolution`); see
     * the P-15 port report's open questions.
     *
     * @param  iterable<object{name?: mixed, sku?: mixed, price?: mixed, available?: mixed}>  $skus
     * @return list<object>
     */
    public static function usedCandidates(iterable $skus): array
    {
        $candidates = [];

        foreach ($skus as $sku) {
            $available = is_object($sku) ? ($sku->available ?? null) : null;
            if ($available !== null && empty($available)) {
                continue;
            }

            $name = is_object($sku) ? ($sku->name ?? '') : '';
            $code = is_object($sku) ? ($sku->sku ?? '') : '';
            $label = trim(((string) $name).' '.((string) $code));
            if ($label === '' || ! preg_match(self::PATTERN, $label)) {
                continue;
            }

            $price = is_object($sku) && isset($sku->price) ? (float) $sku->price : 0.0;
            if ($price > 0) {
                $candidates[] = $sku;
            }
        }

        return $candidates;
    }
}
