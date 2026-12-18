<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Deposit\DepositRule;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Sites\Support\ContentLocale;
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
        return CatalogueProduct::query()
            ->with([
                'translations', 'variants', 'images', 'tariff.tiers',
                'attributeValues' => fn ($values) => $values
                    ->whereNull('catalogue_product_variant_id')
                    ->whereHas('attribute', fn ($attribute) => $attribute->whereIn('code', ProductWeight::CODES))
                    ->with(['attribute', 'option']),
            ])
            ->whereIn('id', $ids)->get()->keyBy('id');
    }

    /**
     * @param  Collection<int, int>  $ids  product ids, in the order to print
     * @param  ?Collection<int, CatalogueProduct>  $loaded  the result of {@see self::load()} when the caller has it already
     * @return list<array{id: int, name: string, url: string, image: mixed, prices: array<string, mixed>, weight: ?string}>
     */
    public static function of(Collection $ids, string $locale, ?Collection $loaded = null): array
    {
        $loaded ??= self::load($ids);
        $rule = RentalShopSetting::current()->depositRule();

        return $ids->map(function (int $id) use ($loaded, $locale, $rule) {
            $product = $loaded[$id];
            $row = ContentLocale::row($product->translations, $locale);

            return [
                // P-590/591/592: the guest lists name a product by its id, as legacy does (`data-product=ID`), so a
                // card has to carry it - the remove button of a list page and the toggles of the other two read it.
                'id' => (int) $product->id,
                'name' => $row?->name ?? $product->slug,
                'url' => StorefrontUrl::catalogue($locale, 'product', $product->slug),
                'image' => $product->images->first(),
                'prices' => self::withDepositPart(CardPrices::of($product), $rule),
                'weight' => ProductWeight::of($product),
            ];
        })->values()->all();
    }

    /**
     * P-467: a list prints the money that stays when a document is left ("OR licence + 1850 грн"). The share is the
     * one {@see DepositLine::part()} computes for the product page and the calculator - no second arithmetic; the
     * card needs only the number, its document names are production's short ones, from the language files.
     *
     * @param  array{rates: ?array<int, ?int>, deposit: ?int, used: ?int}  $prices
     * @return array{rates: ?array<int, ?int>, deposit: ?int, used: ?int, deposit_part: ?int}
     */
    private static function withDepositPart(array $prices, DepositRule $rule): array
    {
        return $prices + ['deposit_part' => DepositLine::part($prices['deposit'], $rule)];
    }

    /**
     * P-477: the prices of one tile outside a list of cards (the home page's collections, a product's two sliders and the cart's
     * suggestions): every tile and row prints the deposit as three lines with sums, so each needs the share too.
     *
     * @return array{rates: ?array<int, ?int>, deposit: ?int, used: ?int, deposit_part: ?int}
     */
    public static function pricesOf(CatalogueProduct $product): array
    {
        return self::withDepositPart(CardPrices::of($product), RentalShopSetting::current()->depositRule());
    }
}
