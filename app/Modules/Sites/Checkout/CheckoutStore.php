<?php

namespace App\Modules\Sites\Checkout;

use Illuminate\Contracts\Session\Session;

/**
 * P-342: what the visitor has typed on the way through the checkout - the contact and the delivery -
 * kept in the same session as the cart and thrown away when the request is sent. It holds text only:
 * no price, nothing about the gear. The order is written once, at the last step, from this and the cart.
 */
final class CheckoutStore
{
    public const KEY = 'prokat.checkout';

    public function __construct(private readonly Session $session) {}

    /** @return array{name: string, phone: string, email: string}|null */
    public function contact(): ?array
    {
        return $this->session->get(self::KEY.'.contact');
    }

    /** @return array{method: string, city: string, branch_name: string, branch_address: string, address: string}|null */
    public function delivery(): ?array
    {
        return $this->session->get(self::KEY.'.delivery');
    }

    /** @param array{name: string, phone: string, email: string} $contact */
    public function putContact(array $contact): void
    {
        $this->session->put(self::KEY.'.contact', $contact);
    }

    /** @param array{method: string, city: string, branch_name: string, branch_address: string, address: string, city_ref?: string, branch_ref?: string} $delivery P-368: the keys ride along with the text */
    public function putDelivery(array $delivery): void
    {
        $this->session->put(self::KEY.'.delivery', $delivery);
    }

    public function forget(): void
    {
        $this->session->forget(self::KEY);
    }
}
