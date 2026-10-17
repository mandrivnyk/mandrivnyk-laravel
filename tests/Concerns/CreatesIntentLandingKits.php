<?php

namespace Tests\Concerns;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;

/**
 * P-321: the twelve products the three intent landings are built from, by `legacy_id`, each with a
 * 14-step tariff, a used variant (the deposit base) and a name in both languages. The prices follow
 * one formula, so a test can compute what a page must print without reading the page.
 */
trait CreatesIntentLandingKits
{
    /** The twelve `legacy_id`s of the landings' kits (config sites.landings). */
    protected const KIT_PRODUCTS = [299, 306, 356, 388, 393, 394, 408, 458, 474, 476, 478, 490];

    /** The price of `$days` days of product `$legacyId`: a distinct value per product and per term. */
    protected function kitTierPrice(int $legacyId, int $days): int
    {
        return (100 + $legacyId) * $days - 3 * ($days - 1);
    }

    /** The used variant's price: the deposit of one unit. */
    protected function kitDeposit(int $legacyId): int
    {
        return 2000 + $legacyId;
    }

    /** @return array<int, CatalogueProduct> legacy_id => product */
    protected function kitProducts(): array
    {
        $products = [];
        foreach (self::KIT_PRODUCTS as $legacyId) {
            $product = $this->product("kit-{$legacyId}", true, "Кіт {$legacyId}", "Кит {$legacyId}");
            $product->update(['legacy_id' => $legacyId]);

            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
            for ($day = 1; $day <= 14; $day++) {
                $tariff->tiers()->create(['day' => $day, 'price' => $this->kitTierPrice($legacyId, $day)]);
            }
            CatalogueProductVariant::create([
                'catalogue_product_id' => $product->id, 'condition' => VariantCondition::Used,
                'price' => $this->kitDeposit($legacyId), 'is_available' => true, 'sort' => 0,
            ]);

            $products[$legacyId] = $product;
        }

        return $products;
    }
}
