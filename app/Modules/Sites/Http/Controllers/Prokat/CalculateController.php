<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Pricing\RentalQuote;
use App\Modules\Sites\Catalogue\CardPrices;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;

/**
 * P-340: `POST /product/<slug>/calculate/` - the price of a rental for the visitor's dates.
 *
 * It prices and nothing else (ADR 0010). It does not ask whether the product is free, does not
 * cap the quantity and does not judge the dates: no past-date check, no lead time, no working
 * days. The only refusals are about the request itself - a date that is not a date, a return
 * before the pickup, a quantity that is not a whole number from 1 - and they say nothing about
 * the park, whichever product is asked.
 *
 * The answer has exactly five keys: `unit_price`, `total`, `deposit`, `days` (billed days) and
 * `weekend`. The arithmetic is {@see RentalQuote} and through it `PriceCalculator`; the deposit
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

        $quote = RentalQuote::for(
            $product,
            CarbonImmutable::createFromFormat('!Y-m-d', (string) $request->input('from')),
            CarbonImmutable::createFromFormat('!Y-m-d', (string) $request->input('to')),
            (float) $request->input('quantity'),
        );

        return response()->json([
            'unit_price' => self::whole($quote->unitPrice),
            'total' => self::whole($quote->totalPrice),
            'deposit' => CardPrices::of($product)['deposit'],
            'days' => $quote->billedDays,
            'weekend' => $quote->weekend,
        ]);
    }

    private static function whole(float $money): int|float
    {
        $rounded = round($money);

        return abs($rounded) < 1e15 ? (int) $rounded : $rounded;
    }
}
