<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Support\Collection;

/**
 * docs/tasks/P-64-create-variant.md, ADR 0023: a product's price and article
 * are derived from its variants, so creating, changing or deleting one can
 * change what the storefront shows for the whole product — the first variant
 * of a product does so at once. This class says that in words, before the
 * save (in the variant form) and after it (in the variants block), so the
 * manager does not find out later.
 *
 * It does not restate the rule: it builds the variant list as it would be
 * after the change, hands it to a clone of the product and reads
 * `CatalogueProduct::price`/`article`/`priceVariant()` off that.
 *
 * Reads only `$product->variants`, which the edit page has loaded.
 */
class VariantPriceImpact
{
    /**
     * @return array{price: ?string, article: ?string, source: ?CatalogueProductVariant}
     */
    public static function state(CatalogueProduct $product, ?Collection $variants = null): array
    {
        $copy = clone $product;
        $copy->setRelation('variants', ($variants ?? $product->variants)->values());

        return [
            'price' => $copy->price,
            'article' => $copy->article,
            'source' => $copy->priceVariant(),
        ];
    }

    /**
     * The product as it stands now, one sentence, for the variants block.
     */
    public static function currentSentence(CatalogueProduct $product): string
    {
        return __('Ціна товару на сайті: :price.', ['price' => self::describe(self::state($product))]);
    }

    /**
     * What saving the form would do. `$editing` is the variant being edited
     * (null when creating), `$values` the form's current state.
     *
     * @param  array<string, mixed>  $values  condition, article, price, sort
     */
    public static function previewSentence(CatalogueProduct $product, ?CatalogueProductVariant $editing, array $values): string
    {
        $before = self::state($product);

        $condition = VariantCondition::tryFrom((string) ($values['condition'] ?? ''));
        if ($condition === null) {
            return __('Зараз: :now. Оберіть стан — тоді буде видно, як зміниться ціна товару.', ['now' => self::describe($before)]);
        }

        $price = $values['price'] ?? null;
        $hypothetical = new CatalogueProductVariant([
            'catalogue_product_id' => $product->id,
            'condition' => $condition,
            'article' => self::blank($values['article'] ?? null),
            'price' => ($price === null || $price === '') ? null : $price,
            'sort' => (int) ($values['sort'] ?? 0),
            // P-163: the form has no availability field, so the variant keeps what it had;
            // a new one gets the column's default (true). Left unset it would count as
            // unavailable and drop out of the price it is about to set.
            'is_available' => $editing?->is_available ?? true,
        ]);
        $hypothetical->id = $editing?->id ?? PHP_INT_MAX;

        $after = self::state($product, self::withVariant($product->variants, $hypothetical));

        $text = __('Зараз: :now. Після збереження: :after.', ['now' => self::describe($before), 'after' => self::describe($after)]);

        if (self::describe($before) === self::describe($after)) {
            return $text.' '.__('Ціна й артикул товару не зміняться.');
        }

        return $text.' '.__('Ціна товару на сайті зміниться одразу.');
    }

    /**
     * What deleting `$variant` would do to the product's price and article.
     */
    public static function deletionSentence(CatalogueProduct $product, CatalogueProductVariant $variant): string
    {
        $before = self::state($product);
        $after = self::state($product, $product->variants->reject(fn (CatalogueProductVariant $v) => $v->id === $variant->id));

        $text = __('Зараз: :now. Після видалення: :after.', ['now' => self::describe($before), 'after' => self::describe($after)]);

        return self::describe($before) === self::describe($after)
            ? $text.' '.__('Ціна й артикул товару не зміняться.')
            : $text.' '.__('Ціна товару на сайті зміниться одразу.');
    }

    /**
     * @param  array{price: ?string, article: ?string, source: ?CatalogueProductVariant}  $state
     */
    public static function describe(array $state): string
    {
        if ($state['source'] === null) {
            return __('ціни немає (у товару немає жодного варіанта)');
        }

        $from = $state['source']->condition === VariantCondition::Used
            ? __('з б/в-варіанта')
            : __('з першого нового варіанта (б/в-варіанта немає)');

        $price = $state['price'] === null
            ? __('ціна порожня')
            : self::money($state['price']);

        $article = $state['article'] === null ? __('артикула немає') : __('артикул :article', ['article' => $state['article']]);

        return "{$price} {$from}, {$article}";
    }

    /**
     * Whole hryvnias — the owner's rule of 2026-10-02: kopecks do not appear
     * on screens. Display only; the column keeps its two decimals.
     */
    public static function money(string|float|int $value): string
    {
        return number_format((float) $value, 0, ',', ' ').' '.__('грн');
    }

    private static function withVariant(Collection $variants, CatalogueProductVariant $variant): Collection
    {
        return $variants
            ->reject(fn (CatalogueProductVariant $v) => $v->id === $variant->id)
            ->push($variant)
            ->sortBy([['sort', 'asc'], ['id', 'asc']])
            ->values();
    }

    private static function blank(mixed $value): ?string
    {
        $value = $value === null ? null : trim((string) $value);

        return $value === '' ? null : $value;
    }
}
