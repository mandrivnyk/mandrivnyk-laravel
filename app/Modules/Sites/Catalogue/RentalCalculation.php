<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Calendar\DateRefused;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Pricing\RentalQuote;
use App\Modules\Rental\Pricing\TariffFactory;
use App\Modules\Sites\Http\Controllers\Prokat\CalculateController;
use App\Modules\Sites\Support\RentalDates;
use Carbon\CarbonImmutable;

/**
 * P-624: the price of a rental for a visitor's dates - the ONE place that works it out.
 *
 * It was the body of {@see CalculateController}, which answers
 * the browser's `fetch` (P-340, P-606). P-624 needs the same numbers on a second road: a visitor with no
 * JavaScript presses the calculator's button, the form goes to the product page as a plain GET, and the
 * SERVER prints the answer (ADR 0033 - the page works, then the script makes it quicker). Two roads to one
 * number is how two numbers are born, so the arithmetic moved here and both roads ask it.
 *
 * What it does NOT do is unchanged, and it is the whole point of P-340: it prices and nothing else
 * (ADR 0010). It does not ask whether the thing is free, does not cap the quantity, and judges no date -
 * except P-387's correction of a period that starts in the past, which is a calendar fact.
 */
class RentalCalculation
{
    /**
     * @return array<string, mixed> the keys of the answer, or `['refused' => <reason>]` when the dates break a
     *                              rule and `auto_correct_dates` is off
     */
    public static function of(CatalogueProduct $product, string $from, string $to, int $quantity): array
    {
        try {
            $dates = RentalDates::normalize($from, $to, (new TariffFactory)->make($product->tariff)->isWeekendEnabled());
        } catch (DateRefused $refused) {
            // P-454: the dates break a rule and the visitor is told which, not given a price for other dates.
            return ['refused' => $refused->reason];
        }

        $quote = RentalQuote::for(
            $product,
            CarbonImmutable::createFromFormat('!Y-m-d', $dates['from']),
            CarbonImmutable::createFromFormat('!Y-m-d', $dates['to']),
            (float) $quantity,
        );

        $total = self::whole($quote->totalPrice);
        $prices = CardPrices::of($product);
        $offer = is_int($total) && PurchaseOffer::applies($total, $prices['used'], $quantity);

        // P-464 (owner, 25.10): the deposit is multiplied by the quantity, as the cart does; the share left in
        // money when a document is left is a share of that sum.
        $deposit = $prices['deposit'] === null ? null : $prices['deposit'] * $quantity;

        return [
            'unit_price' => self::whole($quote->unitPrice),
            'total' => $total,
            'deposit' => $deposit,
            'deposit_part' => DepositLine::part($deposit, RentalShopSetting::current()->depositRule()),
            // P-492: the words come from DepositText, the one place that writes a deposit.
            'deposit_text' => DepositText::forSum($deposit),
            'days' => $quote->billedDays,
            // P-508: "за 5 днів" - the unit may not be glued in the browser (P-474: "за 5" beside a price reads
            // as five PIECES), so the words are made here.
            'days_text' => trans_choice('sites.product.days', $quote->billedDays, ['count' => $quote->billedDays]),
            'weekend' => $quote->weekend,
        ]
        + ($dates['corrected'] ? ['corrected' => true, 'from' => $dates['from'], 'to' => $dates['to'], 'reason' => $dates['reason']] : [])
        + ($offer ? ['offer' => true] : []);
    }

    private static function whole(float $money): int|float
    {
        $rounded = round($money);

        return abs($rounded) < 1e15 ? (int) $rounded : $rounded;
    }
}
