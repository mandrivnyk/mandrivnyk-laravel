/*
 * P-606 / P-612: the ONE place that puts the server's answer into the cart page.
 *
 * Two things now change the cart without drawing it again - the stepper (P-606) and «Видалити» (P-612) -
 * and both are told the same thing by the same endpoint: the line's sum, the two totals of the rental half,
 * the purchase total, the deposit as a SENTENCE (P-464), and the pair the header and the bottom bar print
 * (P-549). Where each of those goes is knowledge about the page's markup, and a second copy of it would rot
 * in silence: rename a class in the view, and one script would keep writing to a node that is no longer
 * there, with nothing red to say so. So it is written once, here, and both scripts ask this file.
 *
 * Nothing in this file does arithmetic. It moves words the server already wrote.
 *
 * Plain JavaScript, no library, no build (ADR 0005, ADR 0033). It is loaded before the two scripts that use
 * it and only alongside them, so a page without a cart never fetches it.
 */
(function () {
    'use strict';

    /** The words of the page, never of this file - it only shows them. */
    function say(text, bad) {
        var node = document.querySelector('.cart-toast') || (function () {
            var made = document.createElement('p');
            made.className = 'cart-toast';
            document.body.appendChild(made);

            return made;
        }());
        node.setAttribute('role', bad ? 'alert' : 'status');
        node.classList.toggle('cart-toast--bad', !!bad);
        node.textContent = text;
        node.classList.add('is-visible');
        setTimeout(function () { node.classList.remove('is-visible'); }, 4000);
    }

    /**
     * A request is in the air for this row: it is dimmed and its own controls are shut, so nothing is pressed
     * twice and nothing looks changed before the server has said so. The wheel keeps its slot either way
     * (P-609), so switching this on and off never moves the stepper.
     */
    function working(line, yes) {
        if (!line) {
            return;
        }
        line.classList.toggle('cart__line--working', yes);
        [].slice.call(line.querySelectorAll('.cart__stepper-step, .cart__remove, .cart__tick')).forEach(function (control) {
            control.disabled = yes;
        });
    }

    /** What the server just said, put where the page keeps it. */
    function show(answer, line) {
        if (!answer) {
            return;
        }
        if (answer.line && line) {
            // The rental half calls its sum `.cart__rent`, the purchase half `.cart__sale-sum` (P-614); the script
            // that patches one patches the other without knowing which half it is looking at.
            var sum = line.querySelector('.cart__rent, .cart__sale-sum');
            if (sum) {
                sum.textContent = answer.line.total;
            }
        }
        var totals = answer.totals || {};
        var rent = document.querySelector('.cart__rent-total');
        if (rent && totals.rent) {
            (rent.querySelector('strong') || rent).textContent = totals.rent;
        }
        var deposit = document.querySelector('.cart__strip .cart__strip-deposit');
        if (deposit && totals.deposit) {
            deposit.outerHTML = totals.deposit;
        }
        var sale = document.querySelector('.cart__sale-total');
        if (sale && totals.sale) {
            (sale.querySelector('strong') || sale).textContent = totals.sale;
        }
        // The header's cart and the bottom bar print ONE reading (P-549, CartSummary), so both are set from
        // this answer rather than each being worked out again.
        if (answer.cart && window.storefrontBar) {
            window.storefrontBar.cart(answer.cart.count, answer.cart.sum_text);
        }
        var link = document.querySelector('[data-cart-link]');
        if (link && answer.cart) {
            var summary = link.getAttribute('data-cart-summary') || '';
            link.textContent = answer.cart.count
                ? summary.replace('%c', answer.cart.count).replace('%s', answer.cart.sum_text)
                : (link.getAttribute('data-cart-word') || link.textContent);
        }
        // P-612: how many the next order takes is COUNTED BY THE SERVER - the choice lives in the session
        // (P-603), not in the checkboxes still on screen.
        if (typeof answer.takes === 'number') {
            var takes = document.querySelector('[data-cart-takes]');
            var button = document.querySelector('[data-cart-checkout]');
            if (takes) {
                takes.textContent = String(answer.takes);
            }
            if (button) {
                button.disabled = answer.takes === 0;
                // P-618: the way on names the number it will take.
                button.textContent = (button.dataset.word || button.textContent).replace(/\s*\(\d+\)\s*$/, '') + ' (' + answer.takes + ')';
            }
        }
        // P-618: what the visitor pays, without the deposit - the kit's summary prints it, and it is the
        // SERVER's sum of the two halves, never these two numbers added up here.
        var payable = document.querySelector('.cart__payable');
        if (payable && totals.payable) {
            payable.textContent = totals.payable;
        }
        var positions = document.querySelector('[data-cart-positions]');
        if (positions && typeof answer.positions === 'number') {
            positions.textContent = String(answer.positions);
        }
    }

    window.cartNumbers = { say: say, show: show, working: working };
}());
