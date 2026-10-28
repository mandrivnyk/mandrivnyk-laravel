<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Rental\Calendar\DateRefused;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Pricing\RentalQuote;
use App\Modules\Rental\Pricing\TariffFactory;
use App\Modules\Sites\Catalogue\CardPrices;
use App\Modules\Sites\Catalogue\DepositLine;
use App\Modules\Sites\Catalogue\DepositText;
use App\Modules\Sites\Catalogue\PurchaseOffer;
use App\Modules\Sites\Support\RentalDates;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;

/**
 * P-340: `POST /product/<slug>/calculate/` - the price of a rental for the visitor's dates.
 *
 * It prices and nothing else (ADR 0010). It does not ask whether the product is free and does not
 * cap the quantity; the pricing ({@see RentalQuote}) judges no date. The one thing this address does
 * with the dates is P-387: a period that begins in the past is moved to start today before it is
 * priced ({@see RentalDates}, production's `auto_correct_dates`), and the answer then also carries the
 * dates it priced (`from`, `to`, `corrected`, and the `reason` it moved them: `past`, `weekend_minimum`, `schedule`) so the page puts them in
 * the fields and says why. P-454 adds the days the shop is open and the weekend minimum to that same step. They are calendar
 * facts, not facts about the park. With `auto_correct_dates` off the answer is 422 with `message` and `reason` instead. The only refusals are about the request itself - a date that is not a date, a return
 * before the pickup, a quantity that is not a whole number from 1 - and they say nothing about
 * the park, whichever product is asked.
 *
 * The answer has exactly five keys (nine when the dates were corrected): `unit_price`, `total`, `deposit`, `days` (billed days) and
 * `weekend`. P-389 adds a sixth, `offer`, when the rental has reached 70 % of the used price
 * ({@see PurchaseOffer}); it is absent with no used price or below the threshold. The owner's
 * decision of 2026-10-20 put it in the BODY and not in a response header: the body is the
 * declared contract and the tests that pin its key set can see it, while a header is invisible
 * to them - `AvailabilityStaysBehindTheBackendTest` would have let `X-Purchase-Offer` through
 * only because that word is not in its list of forbidden ones, and a guard that holds by the
 * incompleteness of a list is no guard. "Buying may be cheaper" is content, a header is transport.
 * The arithmetic is {@see RentalQuote} and through it `PriceCalculator`; the deposit
 * is the number the product page prints (`CardPrices`, P-338). A product without a tariff prices
 * at 0, as legacy's `calculate` did. Money is whole hryvnias (the owner's rule of 2026-10-02).
 */
class CalculateController extends Controller
{
    public function __invoke(Request $request, string $slug): JsonResponse
    {
        $product = CatalogueProduct::query()
            ->with(['tariff.tiers', 'variants'])
            ->where('is_published', true)
            ->where('slug', $slug)
            ->first();

        if ($product === null) {
            return response()->json(['message' => __('sites.calculator.not_found')], 404);
        }

        $validator = Validator::make($request->all(), [
            'from' => ['required', 'string', 'date_format:Y-m-d'],
            'to' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:from'],
            'quantity' => ['required', 'integer', 'min:1'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => __('sites.calculator.invalid')], 422);
        }

        try {
            $dates = RentalDates::normalize(
                (string) $request->input('from'),
                (string) $request->input('to'),
                (new TariffFactory)->make($product->tariff)->isWeekendEnabled(),
            );
        } catch (DateRefused $refused) {
            // P-454: `auto_correct_dates` off - the dates break a rule and the visitor is told which, not given a price for other dates.
            return response()->json(['message' => __('sites.calculator.'.$refused->reason), 'reason' => $refused->reason], 422);
        }

        $quote = RentalQuote::for(
            $product,
            CarbonImmutable::createFromFormat('!Y-m-d', $dates['from']),
            CarbonImmutable::createFromFormat('!Y-m-d', $dates['to']),
            (float) $request->input('quantity'),
        );

        $total = self::whole($quote->totalPrice);
        $prices = CardPrices::of($product);
        $offer = is_int($total) && PurchaseOffer::applies($total, $prices['used'], (int) $request->input('quantity'));

        // P-464 (owner, 25.10): the deposit is multiplied by the quantity, as the cart does; the share left in money when a document is left is a share of that sum.
        $deposit = $prices['deposit'] === null ? null : $prices['deposit'] * (int) $request->input('quantity');

        return response()->json([
            'unit_price' => self::whole($quote->unitPrice),
            'total' => $total,
            'deposit' => $deposit,
            'deposit_part' => DepositLine::part($deposit, RentalShopSetting::current()->depositRule()),
            // P-492: the words come from DepositText, the one place that writes a deposit. The browser inserts
            // them; it no longer glues "АБО <name> + <money>" with a money() of its own, which is how the one
            // code fell apart on the first edit. No deposit means no keys at all, never "+ 0 грн".
            'deposit_text' => DepositText::forSum($deposit),
            'days' => $quote->billedDays,
            // P-508: the badge of the price panel says "за 5 днів", and the unit may not be glued in the browser
            // (P-474: "за 5" beside a price reads as five PIECES). So the words are made here, where they always were.
            'days_text' => trans_choice('sites.product.days', $quote->billedDays, ['count' => $quote->billedDays]),
            'weekend' => $quote->weekend,
        ]
        + ($dates['corrected'] ? ['corrected' => true, 'from' => $dates['from'], 'to' => $dates['to'], 'reason' => $dates['reason']] : [])
        + ($offer ? ['offer' => true] : []));
    }

    private static function whole(float $money): int|float
    {
        $rounded = round($money);

        return abs($rounded) < 1e15 ? (int) $rounded : $rounded;
    }
}
