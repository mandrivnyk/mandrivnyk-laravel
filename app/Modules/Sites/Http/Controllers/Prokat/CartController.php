<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Sites\Cart\CartPage;
use App\Modules\Orders\Sale\NewForSale;
use App\Modules\Orders\Sale\UsedForSale;
use App\Modules\Sites\Cart\CartStore;
use App\Modules\Sites\Cart\SaleCartPage;
use App\Modules\Sites\Cart\SaleCartStore;
use App\Modules\Rental\Calendar\DateRefused;
use App\Modules\Rental\Pricing\TariffFactory;
use App\Modules\Sites\Support\RentalDates;
use App\Modules\Sites\Support\StorefrontUrl;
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
            'datesCorrected' => $request->session()->get('cart_dates_corrected'),
            'datesRefused' => $request->session()->get('cart_dates_refused'),
            'cartUrl' => StorefrontUrl::path(app()->getLocale(), 'cart'),
            'homeUrl' => StorefrontUrl::path(app()->getLocale()),
            'checkoutUrl' => StorefrontUrl::path(app()->getLocale(), 'checkout'),
        ]);
    }

    public function add(Request $request): RedirectResponse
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
            return $this->back($request, true);
        }

        // P-482: a thing that is not let out (ADR 0024) still does not go in, but the rule stands here rather than in
        // the query above, because the two refusals are not the same sentence. "Check the dates and the quantity" is
        // true of a request that is not a request; of this one it is not - the dates and the quantity were right, and
        // the cause is the thing itself. That cause we know, so we say it.
        if (! $product->is_rentable) {
            $request->session()->flash('cart_not_rentable', true);

            return $this->back($request, false);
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
            $request->session()->flash('cart_dates_refused', $refused->reason);

            return $this->back($request, false);
        }
        if ($dates['corrected']) {
            $request->session()->flash('cart_dates_corrected', $dates['reason']);
        }

        (new CartStore($request->session()))->add($product->id, $dates['from'], $dates['to'], (int) $request->input('quantity'));

        return $this->back($request, false);
    }

    /**
     * P-447: "Buy second hand" on a product page. The product's slug in, the first used piece of it nobody holds out:
     * a product with no used piece for sale, or none free, changes nothing and says so.
     */
    public function buy(Request $request): RedirectResponse
    {
        $slug = $request->input('product');
        $product = is_string($slug) && $slug !== ''
            ? CatalogueProduct::query()->with('variants')->where('is_published', true)->where('slug', $slug)->first()
            : null;
        if ($product === null || UsedForSale::variantsOf($product)->isEmpty()) {
            return $this->back($request, true);
        }

        $free = UsedForSale::firstFree($product);
        if ($free === null) {
            $request->session()->flash('cart_sale_taken', true);

            return $this->back($request, false);
        }

        (new SaleCartStore($request->session()))->add($free->id);

        return $this->back($request, false);
    }

    /**
     * P-483: "Buy new" on a product page. The VARIANT's id in (the visitor chose it, the product's slug cannot say which),
     * and it goes into the cart only if its product offers exactly that variant right now ({@see NewForSale::offersOf()}).
     * Anything else - an id that is no variant, a used one, an unpublished product, a variant with nothing left or with a
     * price held back - changes nothing and says so with a sentence of its own (`cart_new_taken`), not the used piece's.
     */
    public function buyNew(Request $request): RedirectResponse
    {
        $id = $request->input('variant');
        $variant = is_string($id) && ctype_digit($id) && strlen($id) < 10
            ? CatalogueProductVariant::query()->with(['product' => fn ($q) => $q->where('is_published', true)])->find((int) $id)
            : null;

        if ($variant === null || $variant->product === null || $variant->condition !== VariantCondition::New
            || ! NewForSale::offersOf($variant->product)->contains('id', $variant->id)) {
            $request->session()->flash('cart_new_taken', true);

            return $this->back($request, false);
        }

        (new SaleCartStore($request->session()))->add($variant->id);

        return $this->back($request, false);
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

    private function back(Request $request, bool $invalid): RedirectResponse
    {
        if ($invalid) {
            $request->session()->flash('cart_invalid', true);
        }

        return redirect()->to($request->getSchemeAndHttpHost().StorefrontUrl::path(app()->getLocale(), 'cart'), 303);
    }
}
