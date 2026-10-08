<?php

namespace Tests\Concerns;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;

/** P-149: a rentable product with a tariff and variants of the given prices. */
trait MakesDepositFixtures
{
    protected function depositLocation(): Location
    {
        return Location::firstOrCreate(['code' => 'shop'], ['name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
    }

    /**
     * @param  array<string, ?float>  $prices  e.g. ['used' => 3800, 'new' => 5420]; a list value adds several of that condition
     */
    protected function depositProduct(string $slug, array $prices = [], array $attrs = []): CatalogueProduct
    {
        $product = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1] + $attrs);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'uk', 'name' => "Намет {$slug}"]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 3, 'weekend_mode' => null]);
        foreach ([1 => 500, 2 => 900, 3 => 1250] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
        $sort = 0;
        foreach ($prices as $condition => $list) {
            foreach ((array) $list as $price) {
                CatalogueProductVariant::create([
                    'catalogue_product_id' => $product->id,
                    'condition' => $condition === 'used' ? VariantCondition::Used : VariantCondition::New,
                    'price' => $price, 'is_available' => true, 'sort' => ++$sort,
                ]);
            }
        }

        return $product->fresh();
    }
}
