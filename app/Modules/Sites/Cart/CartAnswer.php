<?php

namespace App\Modules\Sites\Cart;

use App\Modules\Sites\Support\CartSummary;
use App\Modules\Sites\Support\RentalDates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR 0039 / P-593: what a mutating POST of the storefront answers - JSON to a SCRIPT, a redirect to a plain form.
 *
 * The visitor pressing «Взяти в оренду» used to be thrown onto the cart page, because `add` and `buy` always
 * answered with a 303 to `/cart/`. With a script he now stays on the product page; without one nothing changes at
 * all, which is the whole of ADR 0033's progressive enhancement and the reason there is no second address for this.
 *
 * Three things live here and nowhere else.
 *
 * WHO is asking. One signal, named: the FIRST type the request says it accepts. Our own `fetch` sends
 * `Accept: application/json`; a browser submitting a form sends `text/html` first, always. Not
 * `$request->expectsJson()`, which is three signals in a trench coat (an XHR header, or wantsJson, or...) - a rule
 * about who gets which answer has to be one sentence a person can check.
 *
 * WHAT the numbers are. {@see CartSummary} - the same reading the header and the bottom bar print, so a script can
 * never show a count the cart page would not (P-549, P-589).
 *
 * WHICH sentence a refusal carries. The flags are the ones the cart page has always flashed, and the sentence of
 * each is the SAME line of the language file the page prints (P-482, P-387/P-454, P-494, P-507, P-509). They do not
 * change here - they travel. `CartSentencesAreOneTextTest` renders the cart page with each flag and compares it with
 * the JSON word for word, because this pairing is a silent dependency of exactly the kind this project keeps paying
 * for: a reworded page would otherwise leave the script saying last month's sentence.
 */
final class CartAnswer
{
    /** The one signal that says a script is asking. */
    public const SIGNAL = 'application/json';

    /**
     * The flags that mean NOTHING went in, and the line of the language file each one prints.
     *
     * @var array<string, string>
     */
    private const REFUSALS = [
        'cart_invalid' => 'sites.cart.invalid',
        'cart_not_rentable' => 'sites.cart.not_rentable',
        'cart_variant_needed' => 'sites.cart.variant_needed',
        'cart_no_such_piece' => 'sites.cart.no_such_piece',
        'cart_sale_taken' => 'sites.cart.sale_taken',
        'cart_new_taken' => 'sites.cart.new_taken',
        'cart_quantity_invalid' => 'sites.cart.check_quantity',
    ];

    /** A flag whose sentence is named by its VALUE - the reason - and not by the flag itself. */
    private const BY_REASON = ['cart_dates_refused', 'cart_dates_corrected'];

    public static function asked(Request $request): bool
    {
        return ($request->getAcceptableContentTypes()[0] ?? '') === self::SIGNAL;
    }

    /** Is this flag one that means nothing was put in the cart? */
    public static function isRefusal(string $flag): bool
    {
        return array_key_exists($flag, self::REFUSALS) || $flag === 'cart_dates_refused';
    }

    /**
     * The sentence a flag carries, in the page's language - the very line the cart page prints for it.
     *
     * @param  true|string  $value  what was flashed: `true`, or the reason (the two dates flags)
     */
    public static function sentence(string $flag, bool|string $value): ?string
    {
        if (array_key_exists($flag, self::REFUSALS)) {
            return __(self::REFUSALS[$flag]);
        }
        if (! in_array($flag, self::BY_REASON, true) || ! is_string($value)) {
            return null;
        }

        return __('sites.calculator.'.($flag === 'cart_dates_corrected' ? RentalDates::noticeKey($value) : $value));
    }

    /**
     * The answer itself.
     *
     * @param  array<string, true|string>  $flags  what the page would have flashed
     * @param  string  $toast  the line the visitor sees when it went in
     */
    public static function json(array $flags, string $toast): JsonResponse
    {
        $summary = CartSummary::current();
        $refusal = null;
        $note = null;

        foreach ($flags as $flag => $value) {
            $said = ['flag' => $flag, 'text' => self::sentence($flag, $value)];
            if (self::isRefusal($flag)) {
                $refusal = $said;
            } else {
                $note = $said;
            }
        }

        return response()->json([
            'added' => $refusal === null,
            'cart' => [
                'count' => $summary['count'] ?? 0,
                'sum' => $summary['sum'] ?? 0,
                // Written out here and not in the script: the thousands and the currency are the storefront's
                // own wording, and the bottom bar prints them from this same method (CartSummary::sumText).
                'sum_text' => $summary === null ? '' : CartSummary::sumText($summary['sum']),
            ],
            'toast' => $refusal === null ? $toast : null,
            'refusal' => $refusal,
            'note' => $note,
        ]);
    }
}
