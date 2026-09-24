<?php

namespace App\Modules\Rental\Filament\Support;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalTariff;

/**
 * Load/save logic for `rental_tariffs` and its sparse `rental_tariff_tiers`
 * (docs/architecture/rental-schema.md, "Тариф"). Used by the product
 * Create/Edit pages; the tariff form fields (`tariff.*`, `tariff_tiers.*`)
 * are not real columns on `catalogue_products`, so they are stripped from the
 * form data before it reaches the model and applied here instead.
 *
 * Every one of the 201 imported products carries exactly one tariff row
 * (measured 2026-09-23), including the 7 with an entirely zero tariff, so a
 * product is always given a tariff row here too, defaulted rather than left
 * absent.
 */
trait SyncsTariffAndTiers
{
    /**
     * @return array<string, mixed>
     */
    protected function extractTariffData(array &$data): array
    {
        $tariff = $data['tariff'] ?? [];
        unset($data['tariff']);

        return $tariff;
    }

    /**
     * @return array<int|string, mixed>
     */
    protected function extractTariffTiersData(array &$data): array
    {
        $tiers = $data['tariff_tiers'] ?? [];
        unset($data['tariff_tiers']);

        return $tiers;
    }

    /**
     * @param  CatalogueProduct  $record
     * @return array{tariff: array<string, mixed>, tariff_tiers: array<int, mixed>}
     */
    protected function tariffForFill($record): array
    {
        $tariff = $record->tariff;

        return [
            'tariff' => $tariff
                ? $tariff->only(['currency', 'price_next', 'tier_count', 'weekend_mode'])
                : ['currency' => 'UAH', 'price_next' => 0, 'tier_count' => 14, 'weekend_mode' => null],
            'tariff_tiers' => $tariff ? $tariff->tiers->pluck('price', 'day')->all() : [],
        ];
    }

    /**
     * @param  CatalogueProduct  $product
     * @param  array<string, mixed>  $tariffAttributes
     * @param  array<int|string, mixed>  $tiers  day => price, only for days the
     *                                           form currently renders (bounded by the submitted tier_count) — a day
     *                                           dropped from that range, or left blank, must not survive the save.
     */
    protected function syncTariff($product, array $tariffAttributes, array $tiers): void
    {
        $tariffAttributes = array_merge(
            ['currency' => 'UAH', 'price_next' => 0, 'tier_count' => 14, 'weekend_mode' => null],
            $tariffAttributes,
        );

        /** @var RentalTariff $tariff */
        $tariff = $product->tariff()->updateOrCreate([], $tariffAttributes);

        $keptDays = [];

        foreach ($tiers as $day => $price) {
            // No zero-price rows: a missing tier means "no price for this
            // term", and a stored 0 would read as a free day
            // (docs/tasks/P-04-rental-catalogue-admin.md).
            if (blank($price) || (float) $price === 0.0) {
                continue;
            }

            $tariff->tiers()->updateOrCreate(['day' => (int) $day], ['price' => $price]);
            $keptDays[] = (int) $day;
        }

        $tariff->tiers()->whereNotIn('day', $keptDays)->delete();
    }
}
