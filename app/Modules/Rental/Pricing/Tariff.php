<?php

namespace App\Modules\Rental\Pricing;

/**
 * Value object for a rental tariff: day-based price steps plus the rate used
 * once the period runs past the last configured step.
 *
 * Ported from `shopProkatPricing::unitPrice()` and the `price_1..price_14`,
 * `price_next` columns read by `shopProkatProductPolicy` in
 * ../legacy/prokat/wa-apps/shop/plugins/prokat/lib/classes/shopProkatPricing.class.php.
 *
 * Legacy hard-codes the step boundary at 14 columns and the weekend rate at
 * `price_2`. Here the boundary is simply "the highest configured step", and
 * the weekend rate is read from a configurable step day (`weekendTierDay`,
 * default 2) instead of a hard-coded one — see ADR 0014, deviation 1.
 * Callers must still supply the full legacy day range (1..14, or whatever a
 * given tariff defines) so that a step missing from the middle of the range
 * reads as zero rather than shifting the "largest step" boundary.
 */
final class Tariff
{
    /** @var array<int, float> */
    private readonly array $steps;

    /**
     * @param array<int, float|int> $steps day number => price for that day
     */
    public function __construct(
        array $steps,
        private readonly float $priceNext = 0.0,
        private readonly bool $weekendEnabled = true,
        private readonly int $weekendTierDay = 2,
        private readonly int $weekendBilledDays = 2,
    ) {
        $normalized = [];
        foreach ($steps as $day => $price) {
            $normalized[(int) $day] = (float) $price;
        }

        $this->steps = $normalized;
    }

    public function priceForDay(int $day): float
    {
        return $this->steps[$day] ?? 0.0;
    }

    /**
     * Highest day number with a configured step, i.e. the point at which
     * `price_next` takes over. Zero when the tariff has no steps at all.
     */
    public function maxDay(): int
    {
        if ($this->steps === []) {
            return 0;
        }

        return max(array_keys($this->steps));
    }

    public function priceNext(): float
    {
        return $this->priceNext;
    }

    public function isWeekendEnabled(): bool
    {
        return $this->weekendEnabled;
    }

    /**
     * Day whose step price is used for the whole weekend-promo period.
     * Legacy hard-codes `price_2` (ADR 0014, deviation 1); default here is
     * still 2, so behaviour is unchanged unless a caller overrides it.
     */
    public function weekendTierDay(): int
    {
        return $this->weekendTierDay;
    }

    /**
     * Number of days billed for the weekend promo. Carried on the tariff for
     * callers that need it alongside pricing (e.g. date normalization); the
     * calculator itself does not consult it — the caller already resolves
     * the billed-days/weekend flag before calling `PriceCalculator`.
     */
    public function weekendBilledDays(): int
    {
        return $this->weekendBilledDays;
    }

    /**
     * Whether the tariff has a positive price for a rental of this many
     * (non-weekend) days. Mirrors the same formula `unitPrice()` uses, so
     * callers get one shared basis for deciding whether to reject a period —
     * see the note on `/prokat/add` vs `/prokat/calculate` below.
     *
     * In legacy, `/prokat/add` throws when the *computed* unit price is
     * `<= 0` (shopProkatPluginFrontendProkatAdd.controller.php:49-52), while
     * `/prokat/calculate` never checks and silently returns a zero total
     * (prokatCalculate.controller.php:33-40). `hasPriceFor()` does not
     * decide which behaviour a caller should have — it only removes the
     * need for each caller to reimplement the same "is this tariff usable"
     * arithmetic; the calculator itself never throws.
     */
    public function hasPriceFor(int $days): bool
    {
        $days = max(1, $days);
        $max = $this->maxDay();

        if ($max === 0) {
            return false;
        }

        if ($days <= $max) {
            return $this->priceForDay($days) > 0;
        }

        return ($this->priceForDay($max) + ($days - $max) * $this->priceNext) > 0;
    }
}
