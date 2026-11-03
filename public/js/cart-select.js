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
    if (!form || document.querySelectorAll('.cart__tick').length === 0) {
        return;
    }

    /*
     * P-612: the ticks are read from the DOM every time, not kept in an array from load.
     *
     * «Видалити» now takes a row OUT of the page without drawing it again, and a cached array would still
     * hold that row's checkbox - detached, invisible and still counted. The count in «Оформити заявку»
     * would then name a line that is not in the cart, which is exactly the kind of wrong number nothing
     * turns red over.
     */
    function ticked() {
        return [].slice.call(document.querySelectorAll('.cart__tick'));
    }

    var WAIT = 600;
    var button = document.querySelector('[data-cart-checkout]');
    if (button) {
        button.dataset.word = button.textContent.replace(/\s*\(\d+\)\s*$/, '').trim();
    }
    var takes = document.querySelector('[data-cart-takes]');
    var timer = null;

    function counted() {
        return ticked().filter(function (tick) { return tick.checked; }).length;
    }

    function say() {
        var many = counted();
        var every = ticked().length;
        if (takes) {
            takes.textContent = String(many);
        }
        if (button) {
            button.disabled = many === 0;
            // P-618: the way on names the number it will take, as the owner's kit has it.
            button.textContent = (button.dataset.word || button.textContent).replace(/\s*\(\d+\)\s*$/, '') + ' (' + many + ')';
        }
        if (box) {
            // P-618: the THIRD state a button could not show - some ticked, not all. `indeterminate` is a
            // property and not an attribute, so it is set on the element and never written into the markup.
            box.checked = many > 0;
            box.indeterminate = many > 0 && many < every;
            word.textContent = many === every ? box.dataset.none : box.dataset.all;
        }
    }

    function send() {
        var body = new FormData(form);
        ticked().forEach(function (tick) {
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

    // P-618: «Вибрати все» is a checkbox with a label, as the owner's kit draws it. It is still BUILT here
    // and not served: without a script there is nothing it could do, and a dead control is worse than none.
    var all = document.createElement('label');
    all.className = 'cart__tick-all';
    var box = document.createElement('input');
    box.type = 'checkbox';
    box.dataset.all = form.dataset.wordAll || 'Вибрати все';
    box.dataset.none = form.dataset.wordNone || 'Зняти все';
    var word = document.createElement('span');
    all.appendChild(box);
    all.appendChild(word);
    box.addEventListener('change', function () {
        var now = ticked();
        var turnOn = counted() !== now.length;
        now.forEach(function (tick) { tick.checked = turnOn; });
        say();
        clearTimeout(timer);
        timer = setTimeout(send, WAIT);
    });
    form.parentNode.insertBefore(all, form.nextSibling);

    ticked().forEach(function (tick) {
        tick.addEventListener('change', function () {
            say();
            clearTimeout(timer);
            timer = setTimeout(send, WAIT);
        });
    });

    // P-612: what a removal calls after it has taken a row out, so «вибрати все» and the count in the way
    // on speak about the lines that are actually there.
    window.cartTicks = { recount: say };

    say();
}());
