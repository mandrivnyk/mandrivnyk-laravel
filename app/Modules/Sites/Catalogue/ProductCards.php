<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Support\Collection;

/**
 * P-305, P-327, P-344: the card of a product in a listing - name, address, picture, prices - for
 * every page that lists products (a category, a tag). One place, so a second listing cannot grow a
 * second card with prices of its own; the markup is `partials/product-card.blade.php`.
 *
 * Reads nothing about the park's stock or bookings (ADR 0010).
 */
final class ProductCards
{
    /**
     * @param  Collection<int, int>  $ids
     * @return Collection<int, CatalogueProduct> keyed by id, with everything a card reads
     */
    public static function load(Collection $ids): Collection
    {
        return CatalogueProduct::query()->with(['translations', 'variants', 'images', 'tariff.tiers'])->whereIn('id', $ids)->get()->keyBy('id');
    }

    /**
     * @param  Collection<int, int>  $ids  product ids, in the order to print
     * @param  ?Collection<int, CatalogueProduct>  $loaded  the result of {@see self::load()} when the caller has it already
     * @return list<array{name: string, url: string, image: mixed, prices: array<string, mixed>}>
     */
    public static function of(Collection $ids, string $locale, ?Collection $loaded = null): array
    {
        $loaded ??= self::load($ids);

        return $ids->map(function (int $id) use ($loaded, $locale) {
            $product = $loaded[$id];
            $row = $product->translations->firstWhere('locale', $locale) ?? $product->translations->first();

            return [
                'name' => $row?->name ?? $product->slug,
                'url' => StorefrontUrl::catalogue($locale, 'product', $product->slug),
                'image' => $product->images->first(),
                'prices' => CardPrices::of($product),
            ];
        })->values()->all();
    }
}
