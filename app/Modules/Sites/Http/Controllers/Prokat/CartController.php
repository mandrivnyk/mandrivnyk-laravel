<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Orders\Sale\NewForSale;
use App\Modules\Orders\Sale\UsedForSale;
use App\Modules\Rental\Calendar\DateRefused;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Pricing\TariffFactory;
use App\Modules\Sites\Cart\CartAnswer;
use App\Modules\Sites\Cart\CartPage;
use App\Modules\Sites\Cart\CartStore;
use App\Modules\Sites\Cart\SaleCartPage;
use App\Modules\Sites\Cart\SaleCartStore;
use App\Modules\Sites\Catalogue\RentalVariants;
use App\Modules\Sites\Support\RentalDates;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

/**
 * P-341: `/cart/` - the rental cart. Add (from the product page's calculator), change the quantity,
 * remove a line, and show the lines with the rent and the deposit apart.
 *
 * It never refuses for the park's sake (ADR 0010): no "only N left", no "not on these dates". The
 * only refusals are about the request itself - a date that is not a date, a return before the pickup,
 * a quantity that is not a whole number from 1, a product that is not on the site - and they are the
 * same whichever product is asked. A bad request changes nothing and the cart says "check the dates
 * and the quantity". It creates no order: the checkout does (P-342).
 *
 * P-482: a product that is not let out for rent is refused as well, and with a sentence of its own
 * (`cart_not_rentable`), because there the dates and the quantity are not the cause and must not be blamed.
 *
 * P-447: the same cart also holds used pieces to buy (`buy`, `unbuy`; {@see SaleCartStore}), in a part of its own.
 * A piece somebody else's unfinished request already holds is not put in ("someone has just asked for it"); the
 * rental half above is untouched and still asks nothing about the park.
 */
class CartController extends StorefrontController
{
    public function show(Request $request): Response
    {
        $page = new CartPage(new CartStore($request->session()), app()->getLocale());
        $sale = new SaleCartPage(new SaleCartStore($request->session()), app()->getLocale());

        return $this->page($request, 'sites.prokat.cart', 'cart', [
            'lines' => $page->lines(),
            'totals' => $page->totals(),
            'suggestions' => $page->suggestions(),
            'sale' => $sale->lines(),
            'saleTotal' => $sale->total(),
            'saleKind' => $sale->kind(),
            'newTaken' => (bool) $request->session()->get('cart_new_taken', false),
            'saleTaken' => (bool) $request->session()->get('cart_sale_taken', false),
            'invalid' => (bool) $request->session()->get('cart_invalid', false),
            'notRentable' => (bool) $request->session()->get('cart_not_rentable', false),
            'quantityInvalid' => (bool) $request->session()->get('cart_quantity_invalid', false),
            'noSuchPiece' => (bool) $request->session()->get('cart_no_such_piece', false),
            'variantNeeded' => (bool) $request->session()->get('cart_variant_needed', false),
            'datesCorrected' => $request->session()->get('cart_dates_corrected'),
            'datesRefused' => $request->session()->get('cart_dates_refused'),
            'cartUrl' => StorefrontUrl::path(app()->getLocale(), 'cart'),
            'homeUrl' => StorefrontUrl::path(app()->getLocale()),
            'checkoutUrl' => StorefrontUrl::path(app()->getLocale(), 'checkout'),
        ]);
    }

    public function add(Request $request): RedirectResponse|JsonResponse
    {
        $valid = Validator::make($request->all(), [
            'product' => ['required', 'string'],
            'from' => ['required', 'string', 'date_format:Y-m-d'],
            'to' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:from'],
            'quantity' => ['required', 'integer', 'min:1'],
        ])->passes();

        $product = $valid
            ? CatalogueProduct::query()->with('tariff.tiers')->where('is_published', true)->where('slug', (string) $request->input('product'))->first()
            : null;

        if ($product === null) {
            return $this->answer($request, ['cart_invalid' => true]);
        }

        // P-482: a thing that is not let out (ADR 0024) still does not go in, but the rule stands here rather than in
        // the query above, because the two refusals are not the same sentence. "Check the dates and the quantity" is
        // true of a request that is not a request; of this one it is not - the dates and the quantity were right, and
        // the cause is the thing itself. That cause we know, so we say it.
        if (! $product->is_rentable) {
            return $this->answer($request, ['cart_not_rentable' => true]);
        }

        // P-387: the page's script has already put corrected dates in the fields; this is the same rule for a
        // request that did not pass through it. The cart says so, and the request goes through either way.
        // P-454: the same rule for the open days and the weekend minimum, and with `auto_correct_dates` off the line is refused with the reason.
        try {
            $dates = RentalDates::normalize(
                (string) $request->input('from'),
                (string) $request->input('to'),
                (new TariffFactory)->make($product->tariff)->isWeekendEnabled(),
            );
        } catch (DateRefused $refused) {
            return $this->answer($request, ['cart_dates_refused' => $refused->reason]);
        }
        // Not a refusal: the line goes in, with the dates moved, and the visitor is told so. It travels with the
        // answer rather than being flashed on the spot, because a script that stays on the page never reads a flash.
        $notes = $dates['corrected'] ? ['cart_dates_corrected' => $dates['reason']] : [];

        // P-494: where the new variants differ by their label - size, colour - the visitor picks one, and
        // the line carries it. Where there is nothing to choose between (one label or none), nothing is
        // asked and nothing is stored. A variant that is not among this product's choices is not a choice:
        // we refuse rather than guess, because «Колір: зелений» to someone who gets хакі costs more than
        // saying nothing (the card's own words).
        $locale = app()->getLocale();
        $variant = RentalVariants::chosen($product, $locale, $request->input('variant'));
        if ($variant === null && RentalVariants::needsChoice($product, $locale)) {
            return $this->answer($request, ['cart_variant_needed' => true]);
        }

        (new CartStore($request->session()))->add($product->id, $dates['from'], $dates['to'], (int) $request->input('quantity'), $variant);

        return $this->answer($request, $notes, __('sites.cart.added_rental'));
    }

    /**
     * P-507 (owner, 26.10): ONE entrance for buying. The id of a VARIANT comes in - the visitor picked a row of
     * the page's one list - and the rule that answers is the rule of that variant's own kind:
     *
     *   used - {@see UsedForSale::isOffered()} and nobody holding it, else `cart_sale_taken`;
     *   new  - in {@see NewForSale::offersOf()}, else `cart_new_taken`;
     *   neither - there is no such thing here: an id of another product, of an unpublished one, or of nothing
     *             at all. That answer used to be "check the dates and the quantity", and this request carries
     *             NEITHER - the third branch of the defect P-482 fixed, and the owner's decision of 26.10 is to
     *             fix it here, since this entrance is rewritten anyway. The sentence says the one thing we know.
     *
     * The page now prints the id of a row that cannot be bought (it shows everything and disables what is not
     * available), so this is the first time an unavailable id can reach the server from our own markup.
     * `disabled` is a hint to a browser; the guard is here, and the two phrases stay apart (P-447, P-483).
     */
    public function buy(Request $request): RedirectResponse|JsonResponse
    {
        $id = $request->input('variant');
        $variant = is_string($id) && ctype_digit($id) && strlen($id) < 10
            ? CatalogueProductVariant::query()->with(['product' => fn ($q) => $q->where('is_published', true)])->find((int) $id)
            : null;
        $product = $variant?->product;

        if ($variant === null || $product === null) {
            return $this->answer($request, ['cart_no_such_piece' => true]);
        }

        if ($variant->condition === VariantCondition::Used) {
            if (! UsedForSale::isOffered($variant) || UsedForSale::held([(int) $variant->id]) !== []) {
                return $this->answer($request, ['cart_sale_taken' => true]);
            }
        } elseif (! NewForSale::offersOf($product)->contains('id', $variant->id)) {
            return $this->answer($request, ['cart_new_taken' => true]);
        }

        (new SaleCartStore($request->session()))->add($variant->id);

        return $this->answer($request, [], __('sites.cart.added_sale'));
    }

    public function unbuy(Request $request): RedirectResponse
    {
        (new SaleCartStore($request->session()))->remove((int) $request->input('piece'));

        return $this->back($request, false);
    }

    public function update(Request $request): RedirectResponse
    {
        $valid = Validator::make($request->all(), [
            'line' => ['required', 'string'],
            'quantity' => ['required', 'integer', 'min:1'],
        ])->passes();

        if ($valid) {
            (new CartStore($request->session()))->setQuantity((string) $request->input('line'), (int) $request->input('quantity'));

            return $this->back($request, false);
        }

        // P-509: this request carries `line` and `quantity` and NOTHING else, so "check the dates and the
        // quantity" sends a person to look for a mistake in a field they never filled in. The behaviour is
        // untouched - a wrong quantity is still not applied - only the sentence is its own.
        $request->session()->flash('cart_quantity_invalid', true);

        return $this->back($request, false);
    }

    public function remove(Request $request): RedirectResponse
    {
        (new CartStore($request->session()))->remove((string) $request->input('line'));

        return $this->back($request, false);
    }

    /**
     * P-603: the ticks of the cart - which lines the next order takes.
     *
     * The request says what IS ticked, because that is all a form can say: an unticked checkbox sends
     * nothing. So what is off is worked out here, against the cart as it stands - and a line that was
     * added in another tab in the meantime is ticked, which is the safe way round.
     *
     * Two answers, one for each caller: a form sends the visitor on to the checkout (that button IS
     * «Оформити заявку»), a script sends `stay` and gets 204, because it has already drawn the change.
     */
    public function select(Request $request): RedirectResponse|Response
    {
        $cart = new CartStore($request->session());
        $sale = new SaleCartStore($request->session());

        $cart->selection()->keep(
            array_map('strval', (array) $request->input('lines', [])),
            array_map('strval', array_keys($cart->all())),
            array_map('intval', (array) $request->input('pieces', [])),
            array_map('intval', $sale->all()),
        );

        if ($request->boolean('stay')) {
            return response()->noContent();
        }

        return redirect()->to($request->getSchemeAndHttpHost().StorefrontUrl::path(app()->getLocale(), 'checkout'), 303);
    }

    /**
     * ADR 0039 / P-593: the one exit of `add` and `buy`. A script is answered in JSON and stays where it is; a
     * plain form is answered exactly as before, with a 303 to the cart and the sentence flashed for the page to
     * print. The flags are the same in both branches - they only travel differently ({@see CartAnswer}).
     *
     * @param  array<string, true|string>  $flags  what the cart page would have been told
     * @param  string|null  $toast  the line a script shows when it went in
     */
    private function answer(Request $request, array $flags, ?string $toast = null): RedirectResponse|JsonResponse
    {
        if (CartAnswer::asked($request)) {
            return CartAnswer::json($flags, (string) $toast);
        }

        foreach ($flags as $flag => $value) {
            $request->session()->flash($flag, $value);
        }

        return $this->back($request, false);
    }

    private function back(Request $request, bool $invalid): RedirectResponse
    {
        if ($invalid) {
            $request->session()->flash('cart_invalid', true);
        }

        return redirect()->to($request->getSchemeAndHttpHost().StorefrontUrl::path(app()->getLocale(), 'cart'), 303);
    }
}
