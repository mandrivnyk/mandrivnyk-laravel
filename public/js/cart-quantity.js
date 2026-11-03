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
    if (forms.length === 0) {
        return;
    }

    var WAIT = 600;

    /** The words of the page, never of this file: it only moves them. */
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

    /** What the server just said, put where the page keeps it. */
    function show(answer, line) {
        if (answer.line && line) {
            var sum = line.querySelector('.cart__rent');
            if (sum) {
                sum.textContent = answer.line.total;
            }
        }
        var rent = document.querySelector('.cart__rent-total');
        if (rent && answer.totals) {
            (rent.querySelector('strong') || rent).textContent = answer.totals.rent;
        }
        var deposit = document.querySelector('.cart__strip .cart__strip-deposit');
        if (deposit && answer.totals && answer.totals.deposit) {
            deposit.outerHTML = answer.totals.deposit;
        }
        var sale = document.querySelector('.cart__sale-total');
        if (sale && answer.totals && answer.totals.sale) {
            (sale.querySelector('strong') || sale).textContent = answer.totals.sale;
        }
        // The two numbers of the bar and of the header come from one reading (P-549), so they are set from
        // the same answer rather than each being worked out again.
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
    }

    forms.forEach(function (form) {
        var field = form.querySelector('input[name="quantity"]');
        var submit = form.querySelector('button[type="submit"]');
        if (!field || !submit) {
            return;
        }

        var line = form.closest('tr') || form.parentNode;
        var timer = null;
        var confirmed = parseInt(field.value, 10) || 1;
        var stepper = document.createElement('div');
        stepper.className = 'cart__stepper';

        var out = document.createElement('output');
        out.className = 'cart__stepper-count';
        out.setAttribute('aria-live', 'polite');
        out.textContent = field.value;

        function working(yes) {
            line.classList.toggle('cart__line--working', yes);
            less.disabled = yes || (parseInt(field.value, 10) || 1) <= 1;
            more.disabled = yes;
            [].slice.call(line.querySelectorAll('.cart__remove, .cart__tick')).forEach(function (control) {
                control.disabled = yes;
            });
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
                show(said.answer, line);
            }).catch(function (answer) {
                working(false);
                // Back to the last number the server confirmed, and the page's own sentence if it sent one.
                field.value = String(confirmed);
                out.textContent = String(confirmed);
                less.disabled = confirmed <= 1;
                say((answer && answer.refusal && answer.refusal.text) || form.dataset.labelFailed || '', true);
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
                field.value = String(now);
                out.textContent = String(now);
                less.disabled = now <= 1;
                clearTimeout(timer);
                timer = setTimeout(send, WAIT);
            });

            return node;
        }

        var less = button(-1, form.dataset.labelLess || '−');
        var more = button(1, form.dataset.labelMore || '+');
        less.disabled = (parseInt(field.value, 10) || 1) <= 1;

        var spinner = document.createElement('span');
        spinner.className = 'cart__spinner';
        spinner.setAttribute('aria-hidden', 'true');

        stepper.appendChild(less);
        stepper.appendChild(out);
        stepper.appendChild(more);
        form.appendChild(stepper);
        form.appendChild(spinner);

        // The field keeps the value that is sent, and the button keeps working for a keyboard that reaches
        // it; both are taken off the screen, because the stepper now says the same thing in one control.
        field.hidden = true;
        submit.hidden = true;
    });
}());
