/*
 * P-601 / P-606 / ADR 0040: the quantity of a cart line is a stepper - «− 1 +» - and the change happens
 * WHERE THE VISITOR IS LOOKING, without the page being drawn again.
 *
 * Plain JavaScript, no library, no build (ADR 0005, ADR 0033), and an improvement over something that
 * works: the form it takes over is the one the page is served with, and a browser that never runs this
 * file keeps the number field and «Змінити», which post and reload exactly as before.
 *
 * What it does NOT do is arithmetic. A line's «Разом» comes from the tariff - three days are not three
 * times one day (P-340, P-508) - and the deposit is a sentence, not a number (P-464). So the new quantity
 * is sent to the server and the ANSWER's numbers are put in place: the line's sum, the two totals, the
 * purchase total and the pair the bar and the header print (P-549). P-601 sent the same request by
 * submitting the form, which redrew the whole page: it blinked and jumped to the top, and the owner asked
 * on 03.11 for a spinner and a change on the spot instead.
 *
 * The taps are gathered first: three taps are one request, the number under the thumb moves at once, and
 * while the request is in the air the line is dimmed and its own controls are shut - a second request
 * chasing the first would answer with numbers for a quantity nobody is looking at any more. If the
 * request fails, the number goes back to what the server last confirmed and a quiet line says so: the
 * worst answer here would be a line that looks changed and is not.
 */
(function () {
    'use strict';

    var forms = [].slice.call(document.querySelectorAll('[data-cart-quantity]'));
    if (forms.length === 0 || !window.cartNumbers) {
        return;
    }

    var WAIT = 600;

    // P-606 / P-612: where the server's numbers go, and how a row says it is busy, is ONE piece of
    // knowledge about this page's markup, and it lives in cart-numbers.js - two copies of it would rot
    // in silence. This file keeps only what is the stepper's own.
    var numbers = window.cartNumbers;

    forms.forEach(function (form) {
        var field = form.querySelector('input[name="quantity"]');
        var submit = form.querySelector('button[type="submit"]');
        if (!field || !submit) {
            return;
        }

        // P-618: a line is a `.mc-item` card now (the owner's kit); it was a table row until this card.
        var line = form.closest('.mc-item') || form.closest('tr') || form.parentNode;
        var timer = null;
        var confirmed = parseInt(field.value, 10) || 1;
        // P-614: a thing to BUY has a ceiling - what is left in stock - and a rental line has none: the shop does
        // not say how many tents it owns (ADR 0010). No ceiling named, no ceiling applied.
        var ceiling = parseInt(form.dataset.limit, 10) || 0;
        var stepper = document.createElement('div');
        stepper.className = 'cart__stepper';

        var out = document.createElement('output');
        out.className = 'cart__stepper-count';
        out.setAttribute('aria-live', 'polite');
        out.textContent = field.value;

        function working(yes) {
            numbers.working(line, yes);
            // The shared step shuts every control of the row; «−» has a rule of its own on top of it, because
            // a line is at least one thing whether a request is in the air or not.
            var showing = parseInt(field.value, 10) || 1;
            less.disabled = yes || showing <= 1;
            more.disabled = yes || (ceiling > 0 && showing >= ceiling);
        }

        function send() {
            var body = new FormData(form);
            body.set('quantity', field.value);
            working(true);
            fetch(form.action, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            }).then(function (response) {
                return response.json().then(function (answer) {
                    return { ok: response.ok, answer: answer };
                });
            }).then(function (said) {
                working(false);
                if (!said.ok || !said.answer.ok) {
                    throw said.answer;
                }
                confirmed = said.answer.line ? said.answer.line.quantity : confirmed;
                // The server has the last word on the number: if it brought it down, the stepper follows.
                field.value = String(confirmed);
                out.textContent = String(confirmed);
                less.disabled = confirmed <= 1;
                more.disabled = ceiling > 0 && confirmed >= ceiling;
                numbers.show(said.answer, line);
            }).catch(function (answer) {
                working(false);
                // Back to the last number the server confirmed, and the page's own sentence if it sent one.
                field.value = String(confirmed);
                out.textContent = String(confirmed);
                less.disabled = confirmed <= 1;
                more.disabled = ceiling > 0 && confirmed >= ceiling;
                numbers.say((answer && answer.refusal && answer.refusal.text) || form.dataset.labelFailed || '', true);
            });
        }

        function button(sign, label) {
            var node = document.createElement('button');
            node.type = 'button';
            node.className = 'cart__stepper-step';
            node.textContent = sign < 0 ? '−' : '+';
            node.setAttribute('aria-label', label);
            node.addEventListener('click', function () {
                var now = Math.max(1, (parseInt(field.value, 10) || 1) + sign);
                if (ceiling > 0) {
                    now = Math.min(ceiling, now);
                }
                field.value = String(now);
                out.textContent = String(now);
                less.disabled = now <= 1;
                more.disabled = ceiling > 0 && now >= ceiling;
                clearTimeout(timer);
                timer = setTimeout(send, WAIT);
            });

            return node;
        }

        var less = button(-1, form.dataset.labelLess || '−');
        var more = button(1, form.dataset.labelMore || '+');
        less.disabled = (parseInt(field.value, 10) || 1) <= 1;
        more.disabled = ceiling > 0 && (parseInt(field.value, 10) || 1) >= ceiling;

        var spinner = document.createElement('span');
        spinner.className = 'cart__spinner';
        spinner.setAttribute('aria-hidden', 'true');

        stepper.appendChild(less);
        stepper.appendChild(out);
        stepper.appendChild(more);
        // P-609: the wheel goes in FIRST, to the left of the stepper, and keeps its place whether it is seen
        // or not - the owner asked for the left, and the stepper must not be pushed about by a request.
        form.appendChild(spinner);
        form.appendChild(stepper);

        // The field keeps the value that is sent, and the button keeps working for a keyboard that reaches
        // it; both are taken off the screen, because the stepper now says the same thing in one control.
        field.hidden = true;
        submit.hidden = true;
    });
}());
