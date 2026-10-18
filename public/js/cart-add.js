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

    add.addEventListener('submit', function () {
        ['from', 'to', 'quantity'].forEach(function (name) {
            add.elements[name].value = calculator.elements[name].value;
        });
    });
}());
