/*
 * P-340: the rental calculator of the product page. Plain JavaScript, no build.
 *
 * It sends the dates and the quantity to the page's own `calculate` address and prints the five
 * numbers that come back. It never asks whether the gear is free and never limits the quantity
 * (ADR 0010). The shop's closed dates only produce a note; they do not stop the calculation.
 * P-387: when the answer says the period began in the past and was moved (`corrected`, `from`,
 * `to`), the fields are set to those dates and the note says so - the number on the screen is
 * always the price of the dates in the fields. Setting a value raises no input event, so the
 * correction does not ask again.
 * P-454: the same answer carries the `reason` (`past`, `weekend_minimum`, `schedule`) and the note says that reason's sentence; the
 * server owns the rule (the shop is open Monday to Friday, the weekend is Friday to Monday), the script only shows the result.
 */
(function () {
    'use strict';

    var root = document.querySelector('[data-calculator]');
    if (!root) {
        return;
    }

    var form = root.querySelector('form');
    var note = root.querySelector('[data-calculator-note]');
    var offer = root.querySelector('[data-calculator-offer]');
    var result = root.querySelector('[data-calculator-result]');
    var closed = JSON.parse(root.dataset.closedDates || '[]');
    var currency = root.dataset.currency;
    var serial = 0;

    // P-340: the click-to-open rule of <x-storefront.date-input>; the page has no Alpine to run x-on:click.
    form.addEventListener('click', function (event) {
        var field = event.target;
        if (field.hasAttribute && field.hasAttribute('data-date-input') && typeof field.showPicker === 'function') {
            field.showPicker();
        }
    });

    function money(value) {
        return value === null ? '—' : String(value).replace(/\B(?=(\d{3})+(?!\d))/g, ' ') + ' ' + currency;
    }

    function say(text) {
        note.textContent = text || '';
        note.hidden = !text;
    }

    function calculate() {
        var from = form.elements.from.value;
        var to = form.elements.to.value;
        var quantity = form.elements.quantity.value;
        result.hidden = true;
        if (offer) {
            offer.hidden = true;
        }
        say('');
        if (!from || !to || !/^[1-9][0-9]*$/.test(quantity)) {
            return;
        }

        var notes = [];

        var ticket = ++serial;
        var body = new URLSearchParams({ from: from, to: to, quantity: quantity });
        fetch(root.dataset.url, { method: 'POST', body: body, headers: { Accept: 'application/json' } })
            .then(function (response) {
                return response.json().then(function (data) {
                    return { ok: response.ok, status: response.status, data: data };
                });
            })
            .then(function (answer) {
                if (ticket !== serial) {
                    return;
                }
                if (!answer.ok) {
                    // P-454: a 422 may carry the sentence of a refused date (`auto_correct_dates` off); a plain bad request has the usual one.
                    say(answer.status === 422 ? (answer.data.reason ? answer.data.message : root.dataset.textInvalid) : root.dataset.textFailed);
                    return;
                }
                var data = answer.data;
                root.querySelector('[data-calculator-total]').textContent = money(data.total);
                root.querySelector('[data-calculator-unit]').textContent = money(data.unit_price);
                root.querySelector('[data-calculator-days]').textContent = String(data.days);
                root.querySelector('[data-calculator-deposit]').textContent = money(data.deposit);
                result.hidden = false;
                // P-389: the server decides (70 % of the used price) and says so with `offer` in the body; the block exists only when the product has a used price.
                if (offer && data.offer) {
                    offer.hidden = false;
                }
                if (data.corrected) {
                    form.elements.from.value = data.from;
                    form.elements.to.value = data.to;
                    // P-454: the sentence goes with the reason the server moved the dates.
                    notes.push(data.reason === 'weekend_minimum' ? root.dataset.textWeekendMoved : (data.reason === 'past' ? root.dataset.textPast : root.dataset.textSchedule));
                    from = data.from;
                    to = data.to;
                }
                if (closed.indexOf(from) !== -1 || closed.indexOf(to) !== -1) {
                    notes.push(root.dataset.textClosed);
                }
                if (data.weekend && data.reason !== 'weekend_minimum') {
                    notes.push(root.dataset.textWeekend);
                }
                say(notes.join(' '));
            })
            .catch(function () {
                if (ticket === serial) {
                    say(root.dataset.textFailed);
                }
            });
    }

    form.addEventListener('input', calculate);
    form.addEventListener('change', calculate);
}());
