/*
 * P-601 / ADR 0040: the quantity of a cart line is a stepper - «− 1 +» - and not a field with a button beside it.
 *
 * Plain JavaScript, no library, no build (ADR 0005, ADR 0033), and it is an IMPROVEMENT over something that works:
 * the form it takes over is the one the page is served with, and a browser that never runs this file keeps the
 * number field and «Змінити» exactly as they were.
 *
 * What it does NOT do is arithmetic. A line's «Разом» comes from the tariff - the price of three days is not the
 * price of one times three (P-340) - so the new number is sent to the server and the page is drawn again from what
 * the server says. The taps are gathered first: three taps on «+» are one request, not three, and the number under
 * the thumb changes at once so the wait is never felt on the control itself.
 */
(function () {
    'use strict';

    var forms = [].slice.call(document.querySelectorAll('[data-cart-quantity]'));
    if (forms.length === 0) {
        return;
    }

    var WAIT = 700;

    forms.forEach(function (form) {
        var field = form.querySelector('input[name="quantity"]');
        var submit = form.querySelector('button[type="submit"]');
        if (!field || !submit) {
            return;
        }

        var timer = null;
        var stepper = document.createElement('div');
        stepper.className = 'cart__stepper';

        var out = document.createElement('output');
        out.className = 'cart__stepper-count';
        out.setAttribute('aria-live', 'polite');
        out.textContent = field.value;

        function button(sign, label) {
            var node = document.createElement('button');
            node.type = 'button';
            node.className = 'cart__stepper-step';
            node.textContent = sign < 0 ? '−' : '+';
            node.setAttribute('aria-label', label);
            node.addEventListener('click', function () {
                var now = Math.max(1, (parseInt(field.value, 10) || 1) + sign);
                field.value = String(now);
                out.textContent = String(now);
                // The one guard the server also keeps: a line is at least one thing, and «−» at one does nothing.
                less.disabled = now <= 1;
                clearTimeout(timer);
                timer = setTimeout(function () {
                    form.submit();
                }, WAIT);
            });

            return node;
        }

        var less = button(-1, form.dataset.labelLess || '−');
        var more = button(1, form.dataset.labelMore || '+');
        less.disabled = (parseInt(field.value, 10) || 1) <= 1;

        stepper.appendChild(less);
        stepper.appendChild(out);
        stepper.appendChild(more);
        form.appendChild(stepper);

        // The field keeps the value that is sent, and the button keeps working for a keyboard that reaches it;
        // both are taken off the screen, because the stepper now says the same thing in one control.
        field.hidden = true;
        submit.hidden = true;
    });
}());
