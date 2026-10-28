/*
 * P-341: "add to cart" on the product page. The cart takes the calculator's own fields - the two dates and
 * the quantity - so the visitor types them once; the form is posted as a plain form, and the answer is the
 * cart page. It asks nothing about the gear and never limits the quantity (ADR 0010).
 */
(function () {
    'use strict';

    var calculator = document.querySelector('[data-calculator] form');
    var add = document.querySelector('[data-cart-add]');
    if (!calculator || !add) {
        return;
    }

    add.addEventListener('submit', function (event) {
        /*
         * P-536: the dates live in the CALCULATOR's form, and a browser only checks the form it is sending -
         * so `required` on them was asking nobody, and an empty "Повернути" travelled as `to=""` to a server
         * that refused it, leaving the visitor in an empty cart on another page. Ask the calculator first.
         *
         * `reportValidity()` and not a message of our own: the browser's is already translated into the
         * visitor's language, is read by a screen reader, and puts the cursor in the empty field itself.
         * The calculator's form carries `onsubmit="return false"`, so asking it submits nothing.
         *
         * The select of the variant lives in THIS form (P-494), so the browser checks it on its own before
         * this handler ever runs - the two halves of the question are asked by the same mechanism.
         */
        if (!calculator.reportValidity()) {
            event.preventDefault();

            return;
        }
        ['from', 'to', 'quantity'].forEach(function (name) {
            add.elements[name].value = calculator.elements[name].value;
        });
    });
}());
