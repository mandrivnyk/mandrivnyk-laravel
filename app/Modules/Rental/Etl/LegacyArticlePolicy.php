<?php

namespace App\Modules\Rental\Etl;

/**
 * `catalogue_products.article` — docs/tasks/E-04-product-identifiers-etl.md.
 *
 * Not a new naming convention: it is the same б/в SKU selection
 * `LegacyUsedPricePolicy` already makes for `used_price`
 * (`LegacyUsedPricePolicy::usedCandidates()` — available, labeled б/в,
 * priced above zero, minimum price wins), reused for that SKU's `sku`
 * field instead of its `price` field.
 *
 * Order:
 *
 *  1. the code of the SKU `used_price` is taken from (the minimum-priced
 *     б/в candidate). A blank code there is `null` — never falls through
 *     to (2): a product that *has* a б/в SKU is not treated as if it had
 *     none, even when that one SKU carries no code (measured: 36 of 183
 *     products with at least one б/в SKU land here, all with a blank
 *     code — a fallback would silently invent an unrelated value for
 *     them);
 *  2. only when there is no б/в candidate at all: if every SKU of the
 *     product (the full pool, `LegacyCatalogueSource::productSkuCodes()`)
 *     carries the exact same non-blank code, that code;
 *  3. otherwise `null`.
 *
 * When several б/в candidates carry *different* codes, (1) still wins —
 * the value is not invented, it is the very code `used_price` is pinned
 * to — but `ArticleResolution::$conflict` flags the product so the other
 * code(s) are reported rather than silently dropped ("Коли б/в-артикулів
 * кілька", E-04).
 */
final class LegacyArticlePolicy
{
    /**
     * @param  iterable<object{name?: mixed, sku?: mixed, price?: mixed, available?: mixed}>  $usedPriceSkus
     * @param  list<string>  $allSkuCodes  every SKU code of the product, in legacy id order
     */
    public static function resolve(iterable $usedPriceSkus, array $allSkuCodes): ArticleResolution
    {
        $candidates = LegacyUsedPricePolicy::usedCandidates($usedPriceSkus);

        if ($candidates !== []) {
            $minPrice = min(array_map(fn ($candidate) => (float) $candidate->price, $candidates));

            $chosenCode = null;
            $chosenAssigned = false;
            $distinctCodes = [];

            foreach ($candidates as $candidate) {
                $code = self::normalize(is_object($candidate) ? ($candidate->sku ?? null) : null);
                if ($code !== null) {
                    $distinctCodes[$code] = true;
                }

                // The first candidate at the minimum price, in the order
                // given — the same one `min()` picks the price from, so
                // its own code (blank or not) is the chosen value, not
                // the first *coded* candidate encountered.
                if (! $chosenAssigned && (float) $candidate->price === $minPrice) {
                    $chosenCode = $code;
                    $chosenAssigned = true;
                }
            }

            return new ArticleResolution($chosenCode, count($distinctCodes) > 1);
        }

        $normalized = array_map(self::normalize(...), $allSkuCodes);
        $unique = array_unique($normalized);

        $article = count($normalized) > 0 && count($unique) === 1 && $normalized[0] !== null
            ? $normalized[0]
            : null;

        return new ArticleResolution($article, false);
    }

    /**
     * A blank string (or one made only of whitespace) is not a value
     * ("Порожній рядок і рядок із самих пробілів — це null", E-04).
     */
    private static function normalize(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
