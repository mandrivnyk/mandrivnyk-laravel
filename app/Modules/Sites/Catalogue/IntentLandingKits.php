<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Deposit\DepositRule;
use App\Modules\Rental\Deposit\ProductDeposit;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Pricing\PriceCalculator;
use App\Modules\Rental\Pricing\Tariff;
use App\Modules\Sites\Support\ContentLocale;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Support\Facades\Log;

/**
 * P-321: the prices of a landing's kits. Ports `shopProkatPlugin::rentalKit()`
 * (shopProkat.plugin.php:655-715) - a kit is `legacy_id => quantity`, and for every term the price
 * of the kit is the sum of `(int) round(total(tariff, term, quantity))` over its items; the
 * deposit is the sum of `(int) round(unit deposit * quantity)`.
 *
 * **Where it differs from legacy, on purpose.** Legacy skips an item it cannot find (unpublished,
 * not let out for rent, no day-1 price) and sums the rest, so a kit quietly loses a tent and goes
 * on printing a total. Here a kit with ANY item missing is **not priced at all**: it is reported as
 * incomplete with the `legacy_id`s that are missing, and the event goes to the log. The page says
 * so aloud and prints no total that would be a wrong one. (A table of independent rows is
 * different - the rows that exist are shown, and the missing ones are named in the same way.)
 *
 * The tariff is built from the stored tiers as {@see RentalPriceTable} does, the arithmetic is
 * {@see PriceCalculator} (legacy `shopProkatPricing`), the deposit is {@see ProductDeposit}
 * (P-149). Whole hryvnias (the owner's rule). Nothing here reads the park's stock, the fleet or
 * the bookings: a kit of ten sleeping bags does not ask whether there are ten (ADR 0010).
 */
final class IntentLandingKits
{
    /** @var array<int, CatalogueProduct> legacy_id => product, for the products found */
    private array $products = [];

    private readonly DepositRule $rule;

    /**
     * @param  list<int>  $legacyIds  every product of the page, loaded once
     */
    public function __construct(private readonly string $locale, array $legacyIds)
    {
        $this->products = CatalogueProduct::query()
            ->with(['translations', 'variants', 'tariff.tiers'])
            ->whereIn('legacy_id', $legacyIds)
            ->where('is_published', true)
            ->where('is_rentable', true)
            ->whereHas('tariff.tiers', fn ($q) => $q->where('day', 1)->where('price', '>', 0))
            ->get()
            ->keyBy('legacy_id')
            ->all();

        // `current()` would create the settings row on a first request; the storefront writes nothing.
        $this->rule = RentalShopSetting::query()->orderBy('id')->first()?->depositRule()
            ?? new DepositRule((int) RentalShopSetting::DEFAULTS['deposit_document_percent'], [], []);
    }

    /**
     * @param  array<int, int>  $items  product legacy_id => quantity
     * @param  list<int>  $days  the terms to price
     * @return array{
     *     complete: bool, missing: list<int>,
     *     products: array<int, array{name: string, url: string, quantity: int, prices: array<int, int>, deposit: int}>,
     *     totals: array<int, int>, deposit: int
     * }
     */
    public function price(array $items, array $days): array
    {
        $calculator = new PriceCalculator;
        $missing = [];
        $products = [];
        $totals = array_fill_keys($days, 0);
        $deposit = 0;

        foreach ($items as $legacyId => $quantity) {
            $product = $this->products[$legacyId] ?? null;
            if ($product === null) {
                $missing[] = (int) $legacyId;

                continue;
            }

            $tariff = new Tariff(
                $product->tariff->tiers->pluck('price', 'day')->all(),
                tierCount: (int) $product->tariff->tier_count,
                priceNext: (float) $product->tariff->price_next,
            );
            $prices = [];
            foreach ($days as $day) {
                $prices[$day] = (int) round($calculator->total($tariff, $day, (float) $quantity));
                $totals[$day] += $prices[$day];
            }
            $unit = (int) round(ProductDeposit::for($product, $this->rule)->forQuantity($quantity) ?? 0.0);
            $deposit += $unit;

            $products[$legacyId] = [
                'name' => $this->name($product),
                'url' => StorefrontUrl::catalogue($this->locale, 'product', $product->slug),
                'quantity' => $quantity,
                'prices' => $prices,
                'deposit' => $unit,
            ];
        }

        if ($missing !== []) {
            Log::warning('Intent landing: kit items are missing, the kit is not priced', ['legacy_ids' => $missing, 'locale' => $this->locale]);
        }

        return ['complete' => $missing === [], 'missing' => $missing, 'products' => $products, 'totals' => $totals, 'deposit' => $deposit];
    }

    private function name(CatalogueProduct $product): string
    {
        $row = ContentLocale::row($product->translations, $this->locale);

        return $row?->name ?? $product->slug;
    }
}
