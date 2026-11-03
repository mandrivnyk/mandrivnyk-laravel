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
use App\Modules\Sites\Cart\CartSnapshot;
use App\Modules\Sites\Cart\CartSnapshotPage;
use App\Modules\Sites\Cart\CartStore;
use App\Modules\Sites\Cart\RemovedLines;
use App\Modules\Sites\Cart\SaleCartPage;
use App\Modules\Sites\Cart\SaleCartStore;
use App\Modules\Sites\Catalogue\RentalVariants;
use App\Modules\Sites\Support\CartSummary;
use App\Modules\Sites\Support\RentalDates;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Blade;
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
        $store = new CartStore($request->session());
        $saleStore = new SaleCartStore($request->session());
        $page = new CartPage($store, app()->getLocale());
        $sale = new SaleCartPage($saleStore, app()->getLocale());

        return $this->page($request, 'sites.prokat.cart', 'cart', [
            'lines' => $page->lines(),
            'totals' => $page->totals(),
            'suggestions' => $page->suggestions(),
            'sale' => $sale->lines(),
            'saleTotal' => $sale->total(),
            'saleKind' => $sale->kind(),
            'saleTrimmed' => $sale->trimmed(),
            'newTaken' => (bool) $request->session()->get('cart_new_taken', false),
            'saleTaken' => (bool) $request->session()->get('cart_sale_taken', false),
            'invalid' => (bool) $request->session()->get('cart_invalid', false),
            'notRentable' => (bool) $request->session()->get('cart_not_rentable', false),
            'quantityInvalid' => (bool) $request->session()->get('cart_quantity_invalid', false),
            'noSuchPiece' => (bool) $request->session()->get('cart_no_such_piece', false),
            'variantNeeded' => (bool) $request->session()->get('cart_variant_needed', false),
            'datesCorrected' => $request->session()->get('cart_dates_corrected'),
            'datesRefused' => $request->session()->get('cart_dates_refused'),
            // P-604: the whole set inside one address - what the visitor copies and sends. It is built from
            // the STORE, not from the page: a line the page cannot show today is still part of the set, and
            // whoever opens the link is answered by the same rules the cart answers itself.
            'shareUrl' => $request->getSchemeAndHttpHost().StorefrontUrl::path(app()->getLocale(), 'cart/shared/'.CartSnapshot::encode($store->all(), $saleStore->all())),
            'sharedTaken' => (bool) $request->session()->get('cart_shared_taken', false),
            'sharedEmpty' => (bool) $request->session()->get('cart_shared_empty', false),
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

        // P-614: asking for the same NEW thing again means one more of it, up to what is left in stock; asking for
        // the same used piece again means nothing, because there is one of it. The ceiling is read here rather than
        // in the store: the store never touches the database, and which rule applies is written on the variant.
        // P-625: the product page may now say HOW MANY of a new thing are wanted. A used piece ignores the
        // number entirely - there is one of it - and a new one is taken up to what is left in stock, which is
        // read HERE and not believed from the browser: the field carries a `max` for a person, the ceiling
        // below is for everyone else. Asking again still means one more (P-614), so a page with no number
        // behaves exactly as it did.
        $wanted = $request->input('quantity');
        $wanted = is_string($wanted) && ctype_digit($wanted) && strlen($wanted) < 6 ? max(1, (int) $wanted) : 1;

        $store = new SaleCartStore($request->session());
        if ($variant->condition === VariantCondition::Used) {
            $store->add($variant->id);
        } elseif ($wanted === 1) {
            $store->add($variant->id, NewForSale::availableOf($variant));
        } else {
            $store->setQuantity($variant->id, min($wanted, max(1, NewForSale::availableOf($variant))));
        }

        return $this->answer($request, [], __('sites.cart.added_sale'));
    }

    /** P-612: the same for a piece of the purchase half - one removal, one way of answering it. */
    public function unbuy(Request $request): RedirectResponse|JsonResponse
    {
        $sale = new SaleCartStore($request->session());
        $piece = (int) $request->input('piece');
        // P-627: the same hand on the shoulder for a piece that is bought.
        $quantity = $sale->quantityOf($piece);
        $undo = $quantity < 1 ? null : (new RemovedLines($request->session()))->remember([
            'kind' => 'sale',
            'id' => $piece,
            'quantity' => $quantity,
            'ticked' => $sale->selection()->isPieceTicked($piece),
        ]);
        if ($undo !== null) {
            $request->session()->flash('cart_undo', $undo);
        }

        $sale->remove($piece);

        if (CartAnswer::asked($request)) {
            return $this->numbers($request, null, null, $undo);
        }

        return $this->back($request, false);
    }

    public function update(Request $request): RedirectResponse|JsonResponse
    {
        // P-614: the same address changes the quantity of a line of either half - a rental line names `line`, a new
        // thing to buy names `piece`. One address because to a visitor it is one control, and because the answer a
        // script needs is the same answer in both cases: the cart's numbers after the change.
        if ($request->has('piece')) {
            return $this->requantify($request);
        }

        $valid = Validator::make($request->all(), [
            'line' => ['required', 'string'],
            'quantity' => ['required', 'integer', 'min:1'],
        ])->passes();

        if ($valid) {
            (new CartStore($request->session()))->setQuantity((string) $request->input('line'), (int) $request->input('quantity'));

            // P-606: a script is answered with the NUMBERS, so the page does not have to be drawn again. They
            // are the same numbers the page would print - the line's sum comes from the tariff (P-508), the
            // deposit is the component's own sentence (P-464) - because the one thing a script must not do
            // here is arithmetic of its own.
            if (CartAnswer::asked($request)) {
                return $this->numbers($request, (string) $request->input('line'));
            }

            return $this->back($request, false);
        }

        // P-606: a refusal reaches a script as a refusal, with the page's own sentence (P-509), and the script
        // puts the number back - it never leaves the line looking as though the change had been taken.
        if (CartAnswer::asked($request)) {
            $request->session()->flash('cart_quantity_invalid', true);

            return response()->json(['ok' => false, 'refusal' => ['flag' => 'cart_quantity_invalid', 'text' => __('sites.cart.check_quantity')]], 422);
        }

        // P-509: this request carries `line` and `quantity` and NOTHING else, so "check the dates and the
        // quantity" sends a person to look for a mistake in a field they never filled in. The behaviour is
        // untouched - a wrong quantity is still not applied - only the sentence is its own.
        $request->session()->flash('cart_quantity_invalid', true);

        return $this->back($request, false);
    }

    /**
     * P-614: how many of a NEW thing to buy. The number the visitor asks for is taken as a wish and measured
     * against the stock here, because the page must never hold a quantity the order would refuse; a used piece
     * has no quantity at all, so it is refused with the page's own sentence rather than silently ignored.
     */
    private function requantify(Request $request): RedirectResponse|JsonResponse
    {
        $valid = Validator::make($request->all(), [
            'piece' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'min:1'],
        ])->passes();

        $variant = $valid ? CatalogueProductVariant::query()->with('product')->find((int) $request->input('piece')) : null;
        $store = new SaleCartStore($request->session());

        if ($variant === null || $variant->condition !== VariantCondition::New || $store->quantityOf((int) $variant->id) === 0) {
            if (CartAnswer::asked($request)) {
                $request->session()->flash('cart_quantity_invalid', true);

                return response()->json(['ok' => false, 'refusal' => ['flag' => 'cart_quantity_invalid', 'text' => __('sites.cart.check_quantity')]], 422);
            }
            $request->session()->flash('cart_quantity_invalid', true);

            return $this->back($request, false);
        }

        // Never above what is left: the stepper caps itself too, but the page is not where the truth is kept.
        $store->setQuantity((int) $variant->id, max(1, min(NewForSale::availableOf($variant), (int) $request->input('quantity'))));

        if (CartAnswer::asked($request)) {
            return $this->numbers($request, null, (int) $variant->id);
        }

        return $this->back($request, false);
    }

    /**
     * P-612: a line goes, and a script is answered with what is LEFT rather than with a new page.
     *
     * Nothing about the removal itself changed - the store is the same store, and a plain form still gets its
     * 303. What a script gets back is the cart's own numbers ({@see numbers}), so the row can be taken out
     * where it stands instead of the whole page being drawn again for one line.
     */
    public function remove(Request $request): RedirectResponse|JsonResponse
    {
        $store = new CartStore($request->session());
        $id = (string) $request->input('line');
        // P-627: what is taken out waits under a token, so «Повернути» can put back THIS line with its
        // dates, its quantity, its variant and its tick - not another one that merely looks like it.
        $line = $store->all()[$id] ?? null;
        $undo = $line === null ? null : (new RemovedLines($request->session()))->remember([
            'kind' => 'rent',
            'id' => $id,
            'line' => $line,
            'ticked' => $store->selection()->isTicked($id),
        ]);

        $store->remove($id);

        if (CartAnswer::asked($request)) {
            return $this->numbers($request, null, null, $undo);
        }

        if ($undo !== null) {
            $request->session()->flash('cart_undo', $undo);
        }

        return $this->back($request, false);
    }

    /**
     * P-628: new dates for a line that is already in the cart.
     *
     * The dates are judged exactly as the calculator judges them - by {@see RentalDates}, the shop's
     * calendar and nothing else: a period that starts in the past is moved, the weekend minimum applies,
     * a closed day is stepped over, and `auto_correct_dates` off refuses with the reason. What this
     * address does NOT do is ask whether the thing is free on those days: the storefront says nothing
     * about the park, here as everywhere (ADR 0010), and adding to the cart never asked either (P-341).
     *
     * The numbers come back from the server - the tariff for the new period (P-508/P-340, three days are
     * not three times one day) and the deposit (P-464). The browser is told them; it works out none.
     */
    public function dates(Request $request): RedirectResponse|JsonResponse
    {
        $store = new CartStore($request->session());
        $id = (string) $request->input('line');
        $line = $store->all()[$id] ?? null;

        if ($line === null) {
            return $this->answer($request, ['cart_invalid' => true]);
        }

        $validator = Validator::make($request->all(), [
            'from' => ['required', 'string', 'date_format:Y-m-d'],
            'to' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        if ($validator->fails()) {
            return $this->answer($request, ['cart_invalid' => true]);
        }

        $product = CatalogueProduct::query()->with('tariff.tiers')->find((int) $line['product']);
        if ($product === null) {
            return $this->answer($request, ['cart_invalid' => true]);
        }

        try {
            $dates = RentalDates::normalize(
                (string) $request->input('from'),
                (string) $request->input('to'),
                (new TariffFactory)->make($product->tariff)->isWeekendEnabled(),
            );
        } catch (DateRefused $refused) {
            // P-454: the dates break a rule and the visitor is told which, not given another period quietly.
            return $this->answer($request, [], __('sites.calculator.'.$refused->reason));
        }

        $line['from'] = $dates['from'];
        $line['to'] = $dates['to'];
        $store->put($id, $line);

        if (CartAnswer::asked($request)) {
            return $this->numbers($request, $id);
        }

        if ($dates['corrected']) {
            $request->session()->flash('cart_dates_moved', __('sites.calculator.'.$dates['reason'].'_corrected'));
        }

        return $this->back($request, false);
    }

    /**
     * P-627: «Повернути» - the row goes back exactly as it was, and the token is spent.
     *
     * A token nobody holds, or one already used, puts nothing back and says so: this address changes the
     * cart, so it believes no id a browser sends and takes only what the session itself remembered.
     */
    public function restore(Request $request): RedirectResponse|JsonResponse
    {
        $what = (new RemovedLines($request->session()))->take((string) $request->input('undo'));

        if ($what === null) {
            return $this->answer($request, ['cart_not_restored' => true]);
        }

        if (($what['kind'] ?? null) === 'rent') {
            $line = (array) $what['line'];
            $store = new CartStore($request->session());
            $store->put((string) $what['id'], $line);
            if (! ($what['ticked'] ?? true)) {
                $store->selection()->untick((string) $what['id']);
            }
        } else {
            $sale = new SaleCartStore($request->session());
            $sale->setQuantity((int) $what['id'], (int) $what['quantity']);
            if (! ($what['ticked'] ?? true)) {
                $sale->selection()->untickPiece((int) $what['id']);
            }
        }

        if (CartAnswer::asked($request)) {
            return $this->numbers($request, null);
        }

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

    /**
     * P-604: a cart somebody shared. Nothing is loaded on sight - a link a person opens must not empty
     * the cart they already have - so this page says what the link holds and asks what to do with it.
     * An empty cart has nothing to lose and is filled at once.
     */
    public function shared(Request $request, string $code): RedirectResponse|Response
    {
        $set = CartSnapshot::decode($code);
        $cart = new CartStore($request->session());
        $sale = new SaleCartStore($request->session());

        // What the link holds AND the shop still has. A link outlives a catalogue: a set whose every thing
        // is gone is answered ON the page, not by a silent redirect to a cart that looks untouched - the
        // visitor pressed a link somebody sent them, and «there is nothing here any more» answers that.
        //
        // Through the controller's own `page()`, like every other view: the frame wants its title, its
        // language switch and its canonical, and a view built by hand would be missing all three.
        $lines = (new CartSnapshotPage($set, app()->getLocale()))->lines();

        if ($lines !== [] && $cart->all() === [] && $sale->all() === []) {
            $this->load($request, $set, true);

            return $this->back($request, false);
        }

        return $this->page($request, 'sites.prokat.cart-shared', 'cart/shared/'.$code, [
            'code' => $code,
            'lines' => $lines,
            'cartUrl' => StorefrontUrl::path(app()->getLocale(), 'cart'),
            'title' => __('sites.cart.shared_title'),
            'noindex' => true,
        ]);
    }

    /** P-604: «замінити мій набір» or «додати до нього» - the two answers the page above asks for. */
    public function takeShared(Request $request): RedirectResponse
    {
        $this->load($request, CartSnapshot::decode((string) $request->input('code')), $request->input('mode') === 'replace');

        return $this->back($request, false);
    }

    /**
     * What a shared set becomes in THIS visitor's cart. A product that is gone, unpublished or no longer
     * let out is skipped in silence - the cart already answers that way for a piece somebody else bought
     * (P-507) and for a thing that stopped being rented (P-482), and a link is older than both by design.
     *
     * @param  array{rentals: list<array{product: int, from: string, to: string, quantity: int, variant: int|null}>, pieces: list<int>}  $set
     */
    private function load(Request $request, array $set, bool $replace): void
    {
        $cart = new CartStore($request->session());
        $sale = new SaleCartStore($request->session());

        if ($replace) {
            $cart->clear();
            $sale->clear();
            $cart->selection()->clear();
        }

        $rentable = CatalogueProduct::query()
            ->whereIn('id', array_column($set['rentals'], 'product'))
            ->where('is_published', true)->where('is_rentable', true)
            ->pluck('id')->all();

        $taken = 0;
        foreach ($set['rentals'] as $line) {
            if (! in_array($line['product'], $rentable, true)) {
                continue;
            }
            $cart->add($line['product'], $line['from'], $line['to'], $line['quantity'], $line['variant']);
            $taken++;
        }
        foreach ($set['pieces'] as $id) {
            $sale->add($id);
            $taken++;
        }

        $request->session()->flash($taken > 0 ? 'cart_shared_taken' : 'cart_shared_empty', true);
    }

    /**
     * P-606: the cart's numbers after a change, as a script needs them - the line's own sum, the two totals
     * of the rental half, the purchase total, and the pair the bar and the header print (P-549).
     *
     * Every one of them is read from the SAME page objects the cart view reads; the deposit comes back as the
     * component's rendered sentence, because it is a sentence and not a number (P-464, P-492). Nothing here is
     * computed for the occasion.
     */
    private function numbers(Request $request, ?string $lineId, ?int $pieceId = null, ?string $undo = null): JsonResponse
    {
        $locale = app()->getLocale();
        $page = new CartPage(new CartStore($request->session()), $locale);
        $sale = new SaleCartPage(new SaleCartStore($request->session()), $locale);
        $money = fn (int|float $value) => number_format($value, 0, '', ' ').' '.__('sites.calculator.currency');

        $lines = $page->lines();
        $pieces = $sale->lines();
        $line = null;
        foreach ($lines as $one) {
            if ($one['id'] === $lineId) {
                $line = $one;
            }
        }
        // P-614: a thing to buy answers in the same shape as a rental line - its own quantity and its own sum -
        // so the script that patches one patches the other without knowing which half it is looking at.
        foreach ($pieces as $one) {
            if ($pieceId !== null && $one['id'] === $pieceId) {
                $line = ['id' => (string) $one['id'], 'quantity' => $one['quantity'], 'total' => $one['total']];
            }
        }
        $totals = $page->totals();
        $summary = CartSummary::current();
        // P-612: how many the next order would take, counted HERE. A script that took a row out of the page
        // cannot work this out from what is left on screen - the choice lives in the session (P-603), and a
        // line removed in another tab would make the two disagree.
        $takes = count(array_filter($lines, fn ($one) => $one['ticked'])) + count(array_filter($pieces, fn ($one) => $one['ticked']));

        return response()->json([
            'ok' => true,
            'line' => $line === null ? null : [
                'id' => (string) $line['id'],
                'quantity' => $line['quantity'],
                'total' => $money($line['total']),
                // P-628: a rental line can change its DATES in the cart, so the answer carries them and the
                // billed days with them - from the server, in the page's own words. A piece that is bought
                // has no dates and says so with nulls, which is the same shape either half.
                'pickup' => $line['pickup'] ?? null,
                'return' => $line['return'] ?? null,
                'days' => isset($line['days']) ? __('sites.cart.days', ['count' => $line['days']]) : null,
            ],
            'totals' => [
                'rent' => $money($totals['rent']),
                // The strip is the one place the deposit is written out, and it is the component's words.
                'deposit' => trim(Blade::render(
                    '<x-storefront.deposit :sum="$sum" :label="$label" lines class="cart__strip-deposit" />',
                    ['sum' => $totals['deposit'], 'label' => __('sites.cart.deposit_total')],
                )),
                'sale' => $money($sale->total()),
                // P-618: what the visitor pays, deposit apart (P-464 - it is left and comes back). Summed
                // HERE, from the same two readings the page prints, so a script never adds money of its own.
                'payable' => $money($totals['rent'] + $sale->total()),
            ],
            'cart' => [
                'count' => $summary['count'] ?? 0,
                'sum_text' => $summary === null ? '' : CartSummary::sumText($summary['sum']),
            ],
            // P-612: nothing left. The script asks for the page again rather than building the empty state
            // itself - that state is six branches of the view (the heading, the ticks, the link, the way on),
            // and a script that rebuilt them would be a second, quieter copy of the cart page.
            'empty' => $lines === [] && $pieces === [],
            'rentEmpty' => $lines === [],
            'saleEmpty' => $pieces === [],
            'takes' => $takes,
            // P-618: the badge beside «Кошик» - how many lines the cart holds, both halves together.
            'positions' => count($lines) + count($pieces),
            // P-627: the token «Повернути» presses, when this answer followed a removal.
            'undo' => $undo,
        ]);
    }

    private function back(Request $request, bool $invalid): RedirectResponse
    {
        if ($invalid) {
            $request->session()->flash('cart_invalid', true);
        }

        return redirect()->to($request->getSchemeAndHttpHost().StorefrontUrl::path(app()->getLocale(), 'cart'), 303);
    }
}
