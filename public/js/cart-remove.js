/*
 * P-612: «Видалити» takes the line out WHERE IT STANDS, without the page being drawn again.
 *
 * Plain JavaScript, no library, no build (ADR 0005, ADR 0033), and an improvement over something that
 * works: the forms it takes over are the ones the page is served with, so a browser that never runs this
 * file still presses «Видалити», still posts and still reloads - exactly as before P-606 and this card.
 *
 * It works the same way the stepper does, on purpose: the same request, the same answer, the same place
 * the answer is put (cart-numbers.js). What it adds is the one thing a removal needs and a change of
 * quantity does not - the row LEAVES, and the choice of what the next order takes (P-603) leaves with it.
 * That count is the SERVER's: the choice lives in the session, so a line unticked in another tab would
 * make a count done on screen disagree with the one the checkout will use.
 *
 * Both halves of the cart are here, because to a visitor they are one list: a rental line goes through
 * `remove`, a piece to buy through `unbuy`, and the only difference between them is the address on the
 * form the page already printed.
 *
 * An EMPTY cart is not drawn here. The empty state is six branches of the view - the headings, the ticks,
 * the link, the way on - and a script that rebuilt them would be a second, quieter copy of the cart page,
 * free to disagree with the first. When the answer says nothing is left, the page is asked for again.
 *
 * A failure leaves the row exactly where it was and says so in the page's own words. Taking a line out of
 * the screen that the server still holds would be the worst answer here: the visitor would check out with
 * a thing they believe they removed.
 */
(function () {
    'use strict';

    var forms = [].slice.call(document.querySelectorAll('.cart__line form[action*="/remove/"], .cart__sale-line form[action*="/unbuy/"]'));
    // P-618: a line is a `.mc-item` card inside a `.mc-section`, not a row inside a table.
    if (forms.length === 0 || !window.cartNumbers) {
        return;
    }

    var numbers = window.cartNumbers;

    /*
     * P-627: «Товар видалено · Повернути». The strip is the one the SERVER prints after a removal without a
     * script - same class, same form, same address - so there is one thing to look at and one to style, and
     * a visitor sees the same offer whichever road his browser took. It is built here and not kept hidden in
     * the page because an empty form with a token that does not exist yet is a thing that can be pressed.
     *
     * It stays until the page changes. A strip that slides away after three seconds is a kindness only to
     * whoever is already looking at it.
     */
    function offerToPutItBack(token) {
        if (!token) {
            return;
        }

        var cart = document.querySelector('[data-cart]');
        var words = cart && cart.dataset;
        if (!cart || !words || !words.undoRemoved) {
            return;
        }

        var old = cart.querySelector('[data-cart-undo]');
        if (old) {
            old.remove();
        }

        var form = document.createElement('form');
        form.className = 'cart__undo';
        form.method = 'post';
        form.action = words.undoUrl;
        form.setAttribute('role', 'status');
        form.setAttribute('data-cart-undo', '');

        var csrf = document.createElement('input');
        csrf.type = 'hidden';
        csrf.name = '_token';
        // The token is the one already on the page - every form of the cart carries it. Printing a second
        // copy as an attribute would be the same secret written twice, and `AvailabilityStaysBehindTheBackendTest`
        // compares two renders of this page byte for byte, where a fresh token reads as a difference.
        var onThePage = document.querySelector('input[name="_token"]');
        csrf.value = onThePage ? onThePage.value : '';
        var undo = document.createElement('input');
        undo.type = 'hidden';
        undo.name = 'undo';
        undo.value = token;
        var said = document.createElement('span');
        said.textContent = words.undoRemoved;
        var button = document.createElement('button');
        button.type = 'submit';
        button.textContent = words.undoWord || '';

        form.appendChild(csrf);
        form.appendChild(undo);
        form.appendChild(said);
        form.appendChild(button);
        cart.insertBefore(form, cart.children[1] || null);
    }

    forms.forEach(function (form) {
        var line = form.closest('.mc-item') || form.closest('tr');
        var button = form.querySelector('.cart__remove');
        if (!line || !button) {
            return;
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            numbers.working(line, true);

            fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            }).then(function (response) {
                return response.json().then(function (answer) {
                    return { ok: response.ok, answer: answer };
                });
            }).then(function (said) {
                if (!said.ok || !said.answer.ok) {
                    throw said.answer;
                }
                if (said.answer.empty) {
                    window.location.reload();

                    return;
                }
                var half = line.closest('.mc-section');
                line.remove();
                // The last line of ONE half: its heading, its counter and its total would stand there empty.
                // The whole page is cheaper to be right about than four nodes are (the same reasoning as the
                // empty cart above), and this happens once per cart at most.
                if (half && half.querySelectorAll('.mc-item').length === 0) {
                    window.location.reload();

                    return;
                }
                numbers.show(said.answer, null);
                if (window.cartTicks) {
                    window.cartTicks.recount();
                }
                offerToPutItBack(said.answer.undo);
            }).catch(function (answer) {
                numbers.working(line, false);
                numbers.say((answer && answer.refusal && answer.refusal.text) || form.dataset.labelFailed || '', true);
            });
        });
    });
}());
