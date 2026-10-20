<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Sites\Cart\CartPage;
use App\Modules\Sites\Cart\CartStore;
use App\Modules\Sites\Support\PastDates;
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
 */
class CartController extends StorefrontController
{
    public function show(Request $request): Response
    {
        $page = new CartPage(new CartStore($request->session()), app()->getLocale());

        return $this->page($request, 'sites.prokat.cart', 'cart', [
            'lines' => $page->lines(),
            'totals' => $page->totals(),
            'suggestions' => $page->suggestions(),
            'invalid' => (bool) $request->session()->get('cart_invalid', false),
            'datesCorrected' => (bool) $request->session()->get('cart_dates_corrected', false),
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
            ? CatalogueProduct::query()->where('is_published', true)->where('slug', (string) $request->input('product'))->first()
            : null;

        if ($product === null) {
            return $this->back($request, true);
        }

        // P-387: the page's script has already put corrected dates in the fields; this is the same rule for a
        // request that did not pass through it. The cart says so, and the request goes through either way.
        $dates = PastDates::fix((string) $request->input('from'), (string) $request->input('to'));
        if ($dates['corrected']) {
            $request->session()->flash('cart_dates_corrected', true);
        }

        (new CartStore($request->session()))->add($product->id, $dates['from'], $dates['to'], (int) $request->input('quantity'));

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
        }

        return $this->back($request, ! $valid);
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
