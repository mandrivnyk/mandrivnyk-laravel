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
 * P-455: the visitor types the dates once. The pickup field opens filled with the earliest day the shop gives out (`data-earliest`,
 * from the server, so a closed today is skipped); the dates of the last good answer are kept in localStorage under
 * `prokat-v2-rental-dates` as {from, to} - nothing else - and put back on any product page after being checked again (strict
 * Y-m-d, not before the earliest day, return not before pickup, both on a working day, neither on a closed date); what fails
 * the check is forgotten, not shown. Without storage the calculator works as before. Legacy's rule, prokat-v2.js. The horizon
 * (`maximum_advance_days`) is 0 in production and is not ported. The server stays the judge of every period.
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
    var earliest = root.dataset.earliest || '';
    var workingDays = JSON.parse(root.dataset.workingDays || '[1,2,3,4,5]');
    var STORAGE_KEY = 'prokat-v2-rental-dates';

    function validDay(value) {
        if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) {
            return null;
        }
        var parts = value.split('-');
        var date = new Date(Date.UTC(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2])));
        return date.toISOString().slice(0, 10) === value ? date : null;
    }

    function isOpen(value) {
        var date = validDay(value);
        return date !== null && workingDays.indexOf(date.getUTCDay()) !== -1 && closed.indexOf(value) === -1;
    }

    function forget() {
        try {
            window.localStorage.removeItem(STORAGE_KEY);
        } catch (error) {
            // no storage: the calculator works without it
        }
    }

    function remember(from, to) {
        try {
            window.localStorage.setItem(STORAGE_KEY, JSON.stringify({ from: from, to: to }));
        } catch (error) {
            // no storage: the calculator works without it
        }
    }

    function recall() {
        try {
            var raw = window.localStorage.getItem(STORAGE_KEY);
            if (!raw) {
                return null;
            }
            var saved = JSON.parse(raw);
            if (saved && isOpen(saved.from) && isOpen(saved.to) && saved.from >= earliest && saved.to >= saved.from) {
                return { from: saved.from, to: saved.to };
            }
            forget();
        } catch (error) {
            forget();
        }
        return null;
    }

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
                // P-464: the deposit is the sum for the chosen quantity; "OR document + the share" follows it, one pair for each document of the settings.
                // P-492: both come READY from the server (DepositText), the one code that writes a deposit anywhere. This script formats nothing
                // of it: no money() of its own, no "АБО" glued here. No deposit at all means both nodes are emptied, never "0 грн".
                root.querySelector('[data-calculator-deposit]').textContent = data.deposit_text ? data.deposit_text.sum : '';
                root.querySelector('[data-calculator-deposit-docs]').textContent = data.deposit_text ? data.deposit_text.parts.map(function (p) { return p.text; }).join(' ') : '';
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
                remember(from, to);
            })
            .catch(function () {
                if (ticket === serial) {
                    say(root.dataset.textFailed);
                }
            });
    }

    form.addEventListener('input', calculate);
    form.addEventListener('change', calculate);

    // P-455: the remembered period, else the earliest pickup day; the return stays empty (the owner asked for the pickup only).
    var remembered = recall();
    if (remembered) {
        form.elements.from.value = remembered.from;
        form.elements.to.value = remembered.to;
        calculate();
    } else if (validDay(earliest)) {
        form.elements.from.value = earliest;
    }
}());
