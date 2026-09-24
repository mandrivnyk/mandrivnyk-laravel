<?php

namespace App\Modules\Rental\Etl;

/**
 * Result of `LegacyArticlePolicy::resolve()` — docs/tasks/E-04-product-identifiers-etl.md.
 *
 * `conflict` is true when the б/в-marked SKUs of the product carry more
 * than one distinct code: `article` still gets the code of the SKU
 * `used_price` was taken from (never invented, never blank-filled), but the
 * caller must not let the other code(s) disappear silently — the card asks
 * for such a product to be listed in the reconciliation report, by id.
 */
final class ArticleResolution
{
    public function __construct(
        public readonly ?string $article,
        public readonly bool $conflict,
    ) {}
}
