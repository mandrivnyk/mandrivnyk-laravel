<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Customers\AccountClients;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Delivery\NovaPoshta\Directory;
use App\Modules\Orders\Actions\DeliveryCorrection;
use App\Modules\Orders\Actions\OrderLineRefused;
use App\Modules\Orders\Actions\PlaceSiteRequest;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Sale\SaleRefused;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Settings\PickupPlace;
use App\Modules\Sites\Cart\CartPage;
use App\Modules\Sites\Cart\CartStore;
use App\Modules\Sites\Cart\SaleCartPage;
use App\Modules\Sites\Cart\SaleCartStore;
use App\Modules\Sites\Checkout\CheckoutStore;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * P-342: `/checkout/` - the way from the cart to a request the manager takes in hand: contacts, delivery,
 * confirmation, then "success" or "error". Four things hold it together:
 *
 * - The request is made by {@see PlaceSiteRequest}, which calls the same `CreateOrder` the manager's form
 *   calls. This class writes no order and no booking.
 * - It never refuses for the park's sake (ADR 0010): no date and no quantity is checked, and nothing it
 *   prints depends on the park. What it does refuse is the visitor's own typing - an empty name, a phone
 *   that is not a phone, a delivery with no place - the same whichever product is in the cart.
 * - It is a REQUEST, in every word the visitor reads. There is no online payment (ADR 0010): the page
 *   says the manager sends the payment details after the call, and offers no choice that leads nowhere.
 * - The city and the branch of Nova Poshta are TEXT that can be picked from a list (P-343): when our copy of the
 *   carrier's directory is fresh ({@see Directory::isUsable()}) the page offers the list and a pick writes the
 *   directory's own names into the same three fields; when it is empty or stale the page is exactly what it was
 *   in P-342 - plain text - and the request goes through. The page never asks the carrier's server.
 *
 * P-368: the keys of a pick that the directory knows ({@see self::pickedFromDirectory()}) go on into the order
 * (`delivery_city_ref`, `delivery_branch_ref`); typed text, a stale directory or a key nobody knows leaves them empty. Nothing
 * here asks the carrier to check the pair (legacy did, and refused the order when the carrier did not answer; ADR 0010 does not).
 *
 * P-447: the cart may also hold used pieces to buy ({@see SaleCartPage}); they travel in the same request, as `sale`
 * items of the same order, with no dates and no deposit. A cart of pieces alone is a cart with a line in it. When
 * another unfinished request holds a piece by the time this one is sent, nothing is written, the piece leaves the
 * cart, and the visitor is told so on the cart page.
 *
 * Every step needs a cart with a line in it (else the cart page), and every step after the first needs
 * the one before it. `success` and `error` hold no state and answer the same to anyone.
 */
class CheckoutController extends StorefrontController
{
    public function contacts(Request $request): Response|RedirectResponse
    {
        return $this->guarded($request, null, fn (CartPage $cart, CheckoutStore $store) => $this->view($request, 'contacts', [
            // P-425: a signed-in buyer starts from the account, so the name and number are typed as last time.
            'values' => $store->contact() ?? ($this->account() !== null ? AccountClients::contactsFor($this->account()) : ['name' => '', 'phone' => '', 'email' => '']),
            'problems' => [],
        ]));
    }

    public function saveContacts(Request $request): Response|RedirectResponse
    {
        return $this->guarded($request, null, function (CartPage $cart, CheckoutStore $store) use ($request) {
            $values = [
                'name' => trim((string) $request->input('name')),
                'phone' => trim((string) $request->input('phone')),
                'email' => trim((string) $request->input('email')),
            ];
            $problems = [];
            if ($values['name'] === '' || mb_strlen($values['name']) > 255) {
                $problems['name'] = 'required';
            }
            if (mb_strlen($values['phone']) > 32 || strlen((string) preg_replace('/\D/', '', $values['phone'])) < 9) {
                $problems['phone'] = 'phone';
            }
            if ($values['email'] !== '' && (mb_strlen($values['email']) > 255 || filter_var($values['email'], FILTER_VALIDATE_EMAIL) === false)) {
                $problems['email'] = 'email';
            }

            if ($problems !== []) {
                return $this->view($request, 'contacts', ['values' => $values, 'problems' => $problems])->setStatusCode(422);
            }

            $store->putContact($values);

            return $this->go($request, 'checkout/delivery');
        });
    }

    public function delivery(Request $request): Response|RedirectResponse
    {
        return $this->guarded($request, 'contact', fn (CartPage $cart, CheckoutStore $store) => $this->view($request, 'delivery', [
            'values' => $store->delivery() ?? self::emptyDelivery(),
            'problems' => [],
        ] + $this->directoryFor($store->delivery() ?? [])));
    }

    public function saveDelivery(Request $request): Response|RedirectResponse
    {
        return $this->guarded($request, 'contact', function (CartPage $cart, CheckoutStore $store) use ($request) {
            $values = ['method' => (string) $request->input('method')];
            foreach (['city', 'branch_name', 'branch_address', 'address'] as $field) {
                $values[$field] = trim((string) $request->input($field));
            }

            $problems = [];
            $method = DeliveryMethod::tryFrom($values['method']);
            $refs = ['city_ref' => trim((string) $request->input('city_ref')), 'branch_ref' => trim((string) $request->input('branch_ref'))];
            $values += ['city_ref' => '', 'branch_ref' => ''];
            if ($method === DeliveryMethod::NovaPoshtaBranch) {
                $values = $this->pickedFromDirectory($values, $refs);
            }
            if ($method === null) {
                $problems['method'] = 'method';
            } else {
                $required = match ($method) {
                    DeliveryMethod::Pickup => [],
                    DeliveryMethod::NovaPoshtaBranch => ['city', 'branch_name'],
                    DeliveryMethod::Address => ['city', 'address'],
                };
                foreach ($required as $field) {
                    if ($values[$field] === '') {
                        $problems[$field] = 'required';
                    }
                }
            }
            foreach (['city', 'branch_name', 'branch_address', 'address'] as $field) {
                if (mb_strlen($values[$field]) > 255) {
                    $problems[$field] = 'long';
                }
            }

            if ($problems !== []) {
                return $this->view($request, 'delivery', ['values' => $values, 'problems' => $problems] + $this->directoryFor($refs))->setStatusCode(422);
            }

            $store->putDelivery($values);

            return $this->go($request, 'checkout/confirm');
        });
    }

    public function confirm(Request $request): Response|RedirectResponse
    {
        return $this->guarded($request, 'delivery', fn (CartPage $cart, CheckoutStore $store) => $this->view($request, 'confirm', $this->summary($cart, $store) + ['comment' => '', 'problems' => []]));
    }

    public function place(Request $request): Response|RedirectResponse
    {
        return $this->guarded($request, 'delivery', function (CartPage $cart, CheckoutStore $store) use ($request) {
            $comment = trim((string) $request->input('comment'));
            if (mb_strlen($comment) > 2000) {
                return $this->view($request, 'confirm', $this->summary($cart, $store) + ['comment' => $comment, 'problems' => ['comment' => 'long']])->setStatusCode(422);
            }

            $contact = $store->contact();
            $delivery = $store->delivery();
            $cartStore = new CartStore($request->session());
            // P-603: the ticked lines of the page, not all of them - the rest wait in the cart for an order
            // of their own.
            $shown = array_column($cart->ticked(), 'id');
            $lines = [];
            foreach ($cartStore->all() as $id => $line) {
                if (in_array((string) $id, $shown, true)) {
                    // P-494: the chosen variant travels to the order, so the request carries the very thing
                    // the visitor picked instead of being guessed later (P-472).
                    $lines[] = ['product_id' => $line['product'], 'date_from' => $line['from'], 'date_to' => $line['to'], 'quantity' => $line['quantity'], 'variant_id' => $line['variant'] ?? null];
                }
            }

            $salePage = new SaleCartPage(new SaleCartStore($request->session()), app()->getLocale());
            $sale = $salePage->variantIds();
            // P-614: how many of each NEW thing. The page has already measured every quantity against what is left
            // in stock, so what goes to the order is what the visitor was shown; the order checks it again under
            // its own lock, which is the only check that binds.
            $saleQuantities = $salePage->orderedQuantities();

            try {
                (new PlaceSiteRequest)($contact, $lines, new DeliveryCorrection(
                    DeliveryMethod::from($delivery['method']), $delivery['city'], $delivery['branch_name'], $delivery['branch_address'], $delivery['address'],
                    ($delivery['city_ref'] ?? '') === '' ? null : $delivery['city_ref'], ($delivery['branch_ref'] ?? '') === '' ? null : $delivery['branch_ref'],
                ), $comment === '' ? null : $comment, $this->account(), $sale, $saleQuantities);
            } catch (SaleRefused $e) {
                (new SaleCartStore($request->session()))->remove($e->variantId);
                // P-483: two different events, two different sentences: a used piece somebody else asked for, and a new one that ran out.
                $request->session()->flash($e->isNewGoods ? 'cart_new_taken' : 'cart_sale_taken', true);

                return $this->go($request, 'cart');
            } catch (OrderLineRefused $e) {
                // P-482: a line whose product stopped being rented out between the cart view and the order is not a fault of the
                // application: no report(), and the visitor goes to the cart, which no longer shows that line. A refusal for any other
                // cause (no tariff for the dates) is still the error page: the cart would show the same line again.
                if (! CatalogueProduct::query()->whereIn('id', array_column($lines, 'product_id'))->where('is_rentable', false)->exists()) {
                    report($e);

                    return $this->go($request, 'checkout/error');
                }

                return $this->go($request, 'cart');
            } catch (Throwable $e) {
                report($e);

                return $this->go($request, 'checkout/error');
            }

            // P-603: what went into the order leaves the cart; what the visitor kept unticked stays, and is
            // ticked again - the selection was about THIS order and says nothing about the next one.
            $saleStore = new SaleCartStore($request->session());
            foreach ($shown as $id) {
                $cartStore->remove((string) $id);
            }
            foreach ($sale as $variantId) {
                $saleStore->remove((int) $variantId);
            }
            $cartStore->selection()->clear();
            $store->forget();

            return $this->go($request, 'checkout/success');
        });
    }

    public function success(Request $request): Response
    {
        return $this->page($request, 'sites.prokat.checkout.success', 'checkout/success', $this->frame());
    }

    public function error(Request $request): Response
    {
        return $this->page($request, 'sites.prokat.checkout.error', 'checkout/error', $this->frame());
    }

    /**
     * Runs `$step` when the cart has a line and the step before has been done (`$needs`: `contact` or
     * `delivery`, null for the first step); otherwise sends the visitor to where to begin.
     */
    private function guarded(Request $request, ?string $needs, callable $step): Response|RedirectResponse
    {
        $cart = new CartPage(new CartStore($request->session()), app()->getLocale());
        $store = new CheckoutStore($request->session());

        // P-603: TICKED, not merely present. A cart whose every line is unticked has nothing to order, and
        // sending the visitor through three steps to find that out at the end would be a worse answer.
        if ($cart->ticked() === [] && (new SaleCartPage(new SaleCartStore($request->session()), app()->getLocale()))->ticked() === []) {
            return $this->go($request, 'cart');
        }
        if ($needs !== null && $store->contact() === null) {
            return $this->go($request, 'checkout');
        }
        if ($needs === 'delivery' && $store->delivery() === null) {
            return $this->go($request, 'checkout/delivery');
        }

        return $step($cart, $store);
    }

    /**
     * P-343: what the delivery step needs to offer the lists - or nothing, and then the page is the P-342 one.
     *
     * @param  array{city_ref?: string, branch_ref?: string}  $refs
     * @return array{directory: bool, refs: array{city_ref: string, branch_ref: string}}
     */
    private function directoryFor(array $refs = []): array
    {
        return [
            'directory' => app(Directory::class)->isUsable(),
            'refs' => ['city_ref' => $refs['city_ref'] ?? '', 'branch_ref' => $refs['branch_ref'] ?? ''],
        ];
    }

    /**
     * P-343: a city and a branch picked from the list come as the carrier's keys; the directory's own names go into
     * `city`, `branch_name` and `branch_address` (the fields of P-342, unchanged). A key that is not in a fresh
     * directory picks nothing and the typed text stays, so a stale directory, a made-up key or a script that never
     * ran leaves the request exactly what the visitor wrote.
     *
     * @param  array<string, string>  $values
     * @param  array{city_ref: string, branch_ref: string}  $refs
     * @return array<string, string>
     */
    private function pickedFromDirectory(array $values, array $refs): array
    {
        $picked = app(Directory::class)->pick($refs['city_ref'], $refs['branch_ref']);
        if ($picked['city'] !== null) {
            $values['city'] = $picked['city']->name;
            $values['city_ref'] = $picked['city']->ref;
        }
        if ($picked['branch'] !== null) {
            $values['branch_name'] = $picked['branch']->name;
            $values['branch_address'] = (string) $picked['branch']->address;
            $values['branch_ref'] = $picked['branch']->ref;
        }

        return $values;
    }

    /** @return array{method: string, city: string, branch_name: string, branch_address: string, address: string} */
    private static function emptyDelivery(): array
    {
        return ['method' => '', 'city' => '', 'branch_name' => '', 'branch_address' => '', 'address' => ''];
    }

    /** @return array<string, mixed> */
    private function summary(CartPage $cart, CheckoutStore $store): array
    {
        $delivery = $store->delivery();

        $sale = new SaleCartPage(new SaleCartStore(request()->session()), app()->getLocale());

        return [
            'lines' => $cart->lines(),
            'totals' => $cart->totals(),
            'sale' => $sale->lines(),
            'saleTotal' => $sale->total(),
            'saleKind' => $sale->kind(),
            'contact' => $store->contact(),
            'delivery' => $delivery,
            'deliveryMethod' => DeliveryMethod::from($delivery['method']),
        ];
    }

    /** @param array<string, mixed> $data */
    private function view(Request $request, string $step, array $data): Response
    {
        $tail = $step === 'contacts' ? 'checkout' : 'checkout/'.$step;

        return $this->page($request, 'sites.prokat.checkout.'.$step, $tail, $data + $this->frame() + ['step' => $step]);
    }

    /** P-425: the signed-in buyer, if any (guard `customer`); staff on guard `web` is not one. */
    private function account(): ?CustomerAccount
    {
        $user = auth('customer')->user();

        return $user instanceof CustomerAccount ? $user : null;
    }

    /** @return array<string, mixed> */
    private function frame(): array
    {
        $locale = app()->getLocale();

        return [
            'pickupTown' => PickupPlace::town(),
            'cartUrl' => StorefrontUrl::path($locale, 'cart'),
            'homeUrl' => StorefrontUrl::path($locale),
            'checkoutUrl' => StorefrontUrl::path($locale, 'checkout'),
            'deliveryUrl' => StorefrontUrl::path($locale, 'checkout/delivery'),
            'confirmUrl' => StorefrontUrl::path($locale, 'checkout/confirm'),
        ];
    }

    private function go(Request $request, string $tail): RedirectResponse
    {
        return redirect()->to($request->getSchemeAndHttpHost().StorefrontUrl::path(app()->getLocale(), $tail), 303);
    }
}
