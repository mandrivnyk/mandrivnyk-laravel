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
 * P-569: the rules of the two fields, from legacy's prokat-v2.js. Both start with `min` = the earliest day (the server writes it
 * into the markup); the return's `min` follows the chosen pickup (:297); a return before the pickup carries a custom validity with
 * legacy's sentence, so `reportValidity()` of cart-add.js says it, and the sentence is also shown in the note, because the add
 * button is disabled while the pair is wrong (owner, 30.10) and a disabled button cannot be pressed to hear it.
 */
(function () {
    'use strict';

    var root = document.querySelector('[data-calculator]');
    if (!root) {
        return;
    }

    // P-624: the mark that a script is here. Without it the page keeps the button that sends the form to the
    // server (ADR 0033); with it the answer arrives while the visitor types, and the stylesheet takes the
    // button away. It is put on by THIS file and by nothing else, so the failure is the right way round:
    // a script that did not load leaves the road that works.
    root.classList.add('is-live');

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

    // P-508: the stepper. The number field stays the input - these two buttons only nudge it, and a page without
    // JavaScript loses nothing but them.
    var quantity = root.querySelector('input[name="quantity"]');
    [['[data-calculator-less]', -1], ['[data-calculator-more]', 1]].forEach(function (pair) {
        var button = root.querySelector(pair[0]);
        if (button && quantity) {
            button.addEventListener('click', function () {
                quantity.value = String(Math.max(1, (Number(quantity.value) || 1) + pair[1]));
                quantity.dispatchEvent(new Event('input', {bubbles: true}));
            });
        }
    });

    function money(value) {
        return value === null ? '—' : String(value).replace(/\B(?=(\d{3})+(?!\d))/g, ' ') + ' ' + currency;
    }

    /*
     * P-594 (owner, 02.11): ONE node carried two different kinds of message, drawn the same pale grey - «the return
     * cannot be earlier than the pickup», which BLOCKS the add, looked exactly like «we moved your dates to the
     * nearest working ones», which is a courtesy. The visitor saw a grey line and a dead button and did not connect
     * the two.
     *
     * So the kind is said three times over, because the three readers are different people: a COLOUR for the eye,
     * `role` for the screen reader (alert interrupts, status waits its turn), and the view itself - an alert that is
     * off the screen is brought into it, which a colour cannot do.
     *
     * The texts are untouched: they were always right, and only their dress was wrong.
     */
    function say(text, kind) {
        var alarm = kind === 'alert';
        // The role is set BEFORE the text, or the reader is told the role of a message it has already read.
        note.setAttribute('role', alarm ? 'alert' : 'status');
        note.setAttribute('aria-live', alarm ? 'assertive' : 'polite');
        note.classList.toggle('is-alert', alarm && !!text);
        note.classList.toggle('is-info', !alarm && !!text);
        note.hidden = !text;
        note.textContent = text || '';

        if (!alarm || !text) {
            return;
        }

        var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var box = note.getBoundingClientRect();
        if (box.top < 0 || box.bottom > (window.innerHeight || 0)) {
            note.scrollIntoView({ block: 'center', behavior: calm ? 'auto' : 'smooth' });
        }

        /*
         * One short beat as it appears - the owner's reopening of 02.11, after a pale version he «saw and did not
         * stop at». It is done from here and not from a stylesheet because a class that is ALREADY on the node
         * starts no animation: the second wrong pair in a row would arrive in silence. `transform` only, so nothing
         * on the page moves around it, and nothing at all when the visitor asked for no motion - then the fill and
         * the sign are the whole of the signal, which is why they had to be enough on their own.
         */
        if (!calm && typeof note.animate === 'function') {
            note.animate(
                [{ transform: 'scale(1)' }, { transform: 'scale(1.035)' }, { transform: 'scale(1)' }],
                { duration: 420, easing: 'ease-out' },
            );
        }
    }

    // P-569: the add button waits while the pair is wrong, and only then. Legacy's :499 disables it while a PRESS is being
    // handled (its preflight and its add, :498-575) and never on date input; the owner chose 30.10 to keep this one visible
    // signal and nothing else, because a button that also went out while the price was counted did nothing under a click
    // right after typing - HeaderTermsTest caught exactly that.
    var addButton = root.querySelector('[data-cart-add] button[type="submit"]');
    var wrongPair = false;

    function syncButton() {
        if (addButton) {
            addButton.disabled = wrongPair;
        }
    }

    // P-569: legacy :273, :290, :297. Returns true when both dates are filled and the return is earlier than the pickup.
    function syncPair() {
        var from = form.elements.from.value;
        var to = form.elements.to.value;
        form.elements.to.min = validDay(from) ? from : earliest;
        wrongPair = validDay(from) !== null && validDay(to) !== null && to < from;
        form.elements.to.setCustomValidity(wrongPair ? root.dataset.textReturnBeforePickup : '');
        syncButton();

        return wrongPair;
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
        ++serial;
        if (syncPair()) {
            // P-569: legacy's calculate() stops here and says `invalid`; the server is not asked about a pair it can only refuse.
            say(root.dataset.textReturnBeforePickup, 'alert');

            return;
        }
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
                    say(answer.status === 422 ? (answer.data.reason ? answer.data.message : root.dataset.textInvalid) : root.dataset.textFailed, 'alert');
                    return;
                }
                var data = answer.data;
                root.querySelector('[data-calculator-total]').textContent = money(data.total);
                root.querySelector('[data-calculator-unit]').textContent = money(data.unit_price);
                // P-508: the badge says the billed DAYS in words, and the words come from the server (P-474: "за 5" alone
                // reads as five pieces, so the unit may not be glued in the browser).
                root.querySelector('[data-calculator-days]').textContent = data.days_text || String(data.days);
                // The owner's decision of 26.10: the per-unit line only above one thing.
                var unitRow = root.querySelector('[data-calculator-unit-row]');
                if (unitRow) {
                    unitRow.hidden = Number(root.querySelector('input[name="quantity"]').value) <= 1;
                }
                // P-464: the deposit is the sum for the chosen quantity; "OR document + the share" follows it, one pair for each document of the settings.
                // P-492: both come READY from the server (DepositText), the one code that writes a deposit anywhere. This script formats nothing
                // of it: no money() of its own, no "АБО" glued here. No deposit at all means both nodes are emptied, never "0 грн".
                var sumNode = root.querySelector('[data-calculator-deposit]');
                var docsNode = root.querySelector('[data-calculator-deposit-docs]');
                if (sumNode && docsNode) {
                    sumNode.textContent = data.deposit_text ? data.deposit_text.sum : '';
                    // The pieces come READY (P-492); this only puts them in the same spans the server wrote, so the
                    // document's name keeps its nowrap and never tears mid-phrase.
                    docsNode.textContent = '';
                    (data.deposit_text ? data.deposit_text.parts : []).forEach(function (part) {
                        var span = document.createElement('span');
                        span.className = 'deposit__part';
                        var name = document.createElement('span');
                        name.className = 'deposit__name';
                        name.textContent = part.name;
                        span.append(part.or + ' ', name, ' + ' + part.money);
                        docsNode.append(span, ' ');
                    });
                }
                result.hidden = false;
                // P-389: the server decides (70 % of the used price) and says so with `offer` in the body; the block exists only when the product has a used price.
                if (offer && data.offer) {
                    offer.hidden = false;
                }
                if (data.corrected) {
                    form.elements.from.value = data.from;
                    form.elements.to.value = data.to;
                    syncPair();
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
                // A correction is not an alarm: the visitor must notice that his dates moved, and no more.
                say(notes.join(' '), 'info');
                remember(from, to);
            })
            .catch(function () {
                if (ticket === serial) {
                    say(root.dataset.textFailed, 'alert');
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
    syncPair();
}());
