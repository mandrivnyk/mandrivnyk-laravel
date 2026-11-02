/*
 * P-341, P-593 / ADR 0039: putting a thing in the cart WITHOUT leaving the page.
 *
 * Plain JavaScript, no library, no build (ADR 0005, ADR 0033). Without this file both forms are ordinary forms:
 * the browser posts them, the server answers with a 303 to the cart, and that is exactly what happened before
 * this card. With it, the same address is asked for JSON (the one signal, CartAnswer::SIGNAL), the visitor stays
 * where he is, and three things happen on the page - the photo flies into the cart of the bottom bar, the cart's
 * two numbers grow in the bar AND in the header, and a line says what was done.
 *
 * Legacy does the same (prokat-v2.js `flyProductToCart`, supreme.shop.js), and its numbers are kept: 850 ms for
 * the flight, down to 24 px, fading to 0.15, then the cart cell flashes. `prefers-reduced-motion` means no flight
 * at all - just the flash - as it does there.
 *
 * Nothing here asks about the park, and nothing here decides anything: every sentence it shows, including every
 * refusal, is the server's own (ADR 0010, P-482, P-387/P-454, P-494, P-507).
 */
(function () {
    'use strict';

    var forms = [].slice.call(document.querySelectorAll('[data-cart-add], [data-sale-offers]'));
    if (!forms.length) {
        return;
    }

    var calculator = document.querySelector('[data-calculator] form');
    var bar = null;

    // Legacy's own timings.
    var FLIGHT = 850;
    var SHOW_TOAST = 4000;

    function theBar() {
        // Read on use, not on load: the bar's own script is deferred too, and the order of two deferred files is
        // the order of the tags - but a page that somehow lacks it must still work.
        return bar || (bar = window.storefrontBar || null);
    }

    /* ---- the line that says what happened ---- */

    var toastNode = null;
    var toastTimer = null;

    function toast(text, bad) {
        if (!text) {
            return;
        }
        if (!toastNode) {
            toastNode = document.createElement('p');
            toastNode.className = 'cart-toast';
            document.body.appendChild(toastNode);
        }
        // Built here rather than printed, so a page without this script carries no dead markup (as gallery.js does).
        // A refusal is an alert, a success is a status: the first interrupts a screen reader, the second waits its turn.
        toastNode.setAttribute('role', bad ? 'alert' : 'status');
        toastNode.setAttribute('aria-live', bad ? 'assertive' : 'polite');
        toastNode.classList.toggle('cart-toast--bad', !!bad);
        toastNode.textContent = text;
        toastNode.classList.add('is-visible');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            toastNode.classList.remove('is-visible');
        }, SHOW_TOAST);
    }

    /* ---- the numbers ---- */

    function countTheCart(cart) {
        if (!cart) {
            return;
        }
        if (theBar()) {
            theBar().cart(cart.count, cart.sum_text);
        }
        var link = document.querySelector('[data-cart-link]');
        if (link) {
            var summary = link.getAttribute('data-cart-summary') || '';
            link.textContent = cart.count
                ? summary.replace('%c', cart.count).replace('%s', cart.sum_text)
                : (link.getAttribute('data-cart-word') || link.textContent);
        }
    }

    /* ---- the flight ---- */

    function stillImage() {
        var gallery = document.querySelector('[data-gallery] li.is-active img') || document.querySelector('[data-gallery] img');

        return gallery && gallery.getBoundingClientRect().width ? gallery : null;
    }

    function fly(done) {
        var origin = stillImage();
        var target = theBar() && theBar().node('cart');
        var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        if (!origin || !target || calm || typeof document.body.animate !== 'function') {
            done();

            return;
        }

        var from = origin.getBoundingClientRect();
        var to = target.getBoundingClientRect();
        var clone = document.createElement('div');
        clone.className = 'cart-fly';
        clone.appendChild(origin.cloneNode(true));
        document.body.appendChild(clone);
        // The geometry is of this moment and belongs to no stylesheet: the four numbers are where the photo IS and
        // where the cart IS on this screen, at this scroll. The look of the flying box is in the stylesheet.
        clone.style.top = from.top + 'px';
        clone.style.left = from.left + 'px';
        clone.style.width = from.width + 'px';
        clone.style.height = from.height + 'px';

        var flight = clone.animate([
            { transform: 'translate(0, 0) scale(1)', opacity: 1 },
            {
                transform: 'translate(' + (to.left + to.width / 2 - from.left - from.width / 2) + 'px, '
                    + (to.top + to.height / 2 - from.top - from.height / 2) + 'px) scale(' + (24 / Math.max(from.width, 1)) + ')',
                opacity: 0.15,
            },
        ], { duration: FLIGHT, easing: 'ease-in-out' });

        flight.onfinish = flight.oncancel = function () {
            clone.remove();
            done();
        };
    }

    /* ---- asking ---- */

    function send(form) {
        fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        }).then(function (response) {
            return response.ok ? response.json() : Promise.reject(new Error(String(response.status)));
        }).then(function (answer) {
            countTheCart(answer.cart);

            if (!answer.added) {
                toast(answer.refusal && answer.refusal.text, true);

                return;
            }
            fly(function () {
                if (theBar()) {
                    theBar().highlight('cart');
                }
            });
            // The dates may have been moved (P-387/P-454); that sentence is the server's and outranks the plain
            // «it went in», because it is the one thing the visitor did not ask for.
            toast((answer.note && answer.note.text) || answer.toast, false);
        }).catch(function () {
            // The old way is still there, and it is the right fallback: a failed request must never leave a dead
            // button. The browser posts the form and the cart page answers, exactly as without this script.
            form.submit();
        });
    }

    forms.forEach(function (form) {
        var rental = form.hasAttribute('data-cart-add');

        form.addEventListener('submit', function (event) {
            /*
             * P-536: the dates live in the CALCULATOR's form, and a browser only checks the form it is sending -
             * so `required` on them was asking nobody, and an empty "Повернути" travelled as `to=""` to a server
             * that refused it, leaving the visitor in an empty cart on another page. Ask the calculator first.
             *
             * `reportValidity()` and not a message of our own: the browser's is already translated into the
             * visitor's language, is read by a screen reader, and puts the cursor in the empty field itself.
             * The calculator's form carries `onsubmit="return false"`, so asking it submits nothing.
             *
             * The select of the variant lives in THIS form (P-494), so the browser has checked it on its own
             * before this handler ever runs - the two halves of the question are asked by the same mechanism.
             */
            if (rental && calculator) {
                if (!calculator.reportValidity()) {
                    event.preventDefault();

                    return;
                }
                ['from', 'to', 'quantity'].forEach(function (name) {
                    form.elements[name].value = calculator.elements[name].value;
                });
            }

            if (typeof window.fetch !== 'function' || typeof FormData !== 'function') {
                return;
            }

            event.preventDefault();
            send(form);
        });
    });
}());
