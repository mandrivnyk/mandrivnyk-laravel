/*
 * P-603: the ticks of the cart - which lines the next order takes.
 *
 * Plain JavaScript, no library, no build (ADR 0005, ADR 0033), and an improvement over something that
 * already works: the ticks are ordinary checkboxes in a form the page is served with, so a browser that
 * never runs this file still unticks a line and still presses «Оформити заявку», which takes what is
 * ticked. What this file adds is «вибрати все», the count in the button, and the one thing a form cannot
 * do by itself - keeping the choice when the page is read again without pressing anything.
 *
 * And it does NOT add up money. A cart's sums are the server's (P-340, P-464: the deposit is a sentence,
 * not a number), so when a tick changes, the choice is sent and the page is drawn again from the answer.
 * The ticks are gathered first: three ticks are one request and one redraw, and the count under the
 * thumb changes at once so the wait is never felt on the control itself.
 */
(function () {
    'use strict';

    var form = document.querySelector('[data-cart-select]');
    var ticks = [].slice.call(document.querySelectorAll('.cart__tick'));
    if (!form || ticks.length === 0) {
        return;
    }

    var WAIT = 600;
    var button = document.querySelector('[data-cart-checkout]');
    var takes = document.querySelector('[data-cart-takes]');
    var timer = null;

    function counted() {
        return ticks.filter(function (tick) { return tick.checked; }).length;
    }

    function say() {
        var many = counted();
        if (takes) {
            takes.textContent = '(' + many + ')';
        }
        if (button) {
            button.disabled = many === 0;
        }
        if (all) {
            all.textContent = many === ticks.length ? all.dataset.none : all.dataset.all;
            all.setAttribute('aria-pressed', many === ticks.length ? 'true' : 'false');
        }
    }

    function send() {
        var body = new FormData(form);
        ticks.forEach(function (tick) {
            if (tick.checked) {
                body.append(tick.name, tick.value);
            }
        });
        body.append('stay', '1');
        fetch(form.action, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function () {
                // The sums are the server's, and the deposit is a sentence it writes - so the page is asked
                // for them again rather than guessed at here.
                window.location.reload();
            })
            .catch(function () {
                // The form is still a form: pressing «Оформити заявку» sends the same ticks the ordinary way.
            });
    }

    var all = document.createElement('button');
    all.type = 'button';
    all.className = 'cart__tick-all';
    all.dataset.all = form.dataset.wordAll || 'Вибрати все';
    all.dataset.none = form.dataset.wordNone || 'Зняти все';
    all.addEventListener('click', function () {
        var turnOn = counted() !== ticks.length;
        ticks.forEach(function (tick) { tick.checked = turnOn; });
        say();
        clearTimeout(timer);
        timer = setTimeout(send, WAIT);
    });
    form.parentNode.insertBefore(all, form.nextSibling);

    ticks.forEach(function (tick) {
        tick.addEventListener('change', function () {
            say();
            clearTimeout(timer);
            timer = setTimeout(send, WAIT);
        });
    });

    say();
}());
