<?php

namespace App\Modules\Rental\Pricing;

use App\Modules\Rental\Models\CatalogueProduct;
use Carbon\CarbonImmutable;

/**
 * P-86: the one answer to "what does this line cost", shared by the screen's
 * preview and by the operation that stores the order, so the two cannot drift.
 *
 * Billed days and the weekend flag are read off the dates the way
 * `shopProkatDatePolicy::normalize()` does it at its end: a weekend offer is a
 * pickup on the settings' pickup weekday, a return on the return weekday and
 * a calendar span equal to the promo span; it bills `weekend_billed_days`.
 * Anything else bills the calendar days, at least 1. The price itself comes
 * from {@see PriceCalculator} only.
 *
 * Not ported, on purpose: the rest of `normalize()` (auto-correcting dates,
 * working days, minimum days, lead time). They correct a customer's input; a
 * manager's dates stand (ADR 0010).
 */
final class RentalQuote
{
    public function __construct(
        public readonly int $billedDays,
        public readonly bool $weekend,
        public readonly float $unitPrice,
        public readonly float $totalPrice,
    ) {}

    public function isPriced(): bool
    {
        return $this->unitPrice > 0;
    }

    public static function for(
        CatalogueProduct $product,
        CarbonImmutable $from,
        CarbonImmutable $to,
        float $quantity,
        ?PriceCalculator $calculator = null,
        ?TariffFactory $factory = null,
    ): self {
        $calculator ??= new PriceCalculator;
        $factory ??= new TariffFactory;

        $tariff = $factory->make($product->tariff);
        $settings = $factory->weekendSettings();

        $calendarDays = (int) $from->startOfDay()->diffInDays($to->startOfDay());
        $span = ($settings['return_weekday'] - $settings['pickup_weekday'] + 7) % 7 ?: 7;

        $weekend = $tariff->isWeekendEnabled()
            && $from->dayOfWeek === $settings['pickup_weekday']
            && $to->dayOfWeek === $settings['return_weekday']
            && $calendarDays === $span;

        $billed = $weekend ? $settings['billed_days'] : max(1, $calendarDays);

        return new self(
            $billed,
            $weekend,
            $calculator->unitPrice($tariff, $billed, $weekend),
            $calculator->total($tariff, $billed, $quantity, $weekend),
        );
    }
}
