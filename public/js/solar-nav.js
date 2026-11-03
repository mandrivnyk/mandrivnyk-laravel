/*
 * P-619: the two things the home page's own design needs a script for - the menu of a phone, and the dates
 * a visitor must not be allowed to send back to front.
 *
 * Plain JavaScript, no library, no build (ADR 0005, ADR 0033), and an improvement over something that works
 * without it: the navigation is SERVED open, and the class that lets CSS fold it (`sn-js`) is put on by this
 * file. A browser that never runs it keeps every link on the screen, which is the right failure. The FAQ is
 * `details`/`summary` and needs no script at all.
 *
 * The dates are checked HERE only to say so early and politely. What binds is the server: the catalogue
 * takes the two parameters, checks them again and prices from the tariff (P-307, P-508). A check in the
 * browser is a courtesy, never the rule - which is why the words it shows come from the markup and not from
 * this file (uk/ru live in lang/, ADR 0005).
 */
(function () {
    'use strict';

    var root = document.querySelector('.sn');
    if (!root) {
        return;
    }
    root.classList.add('sn-js');

    var toggle = root.querySelector('[data-menu-toggle]');
    var menu = root.querySelector('#sn-nav-links');
    if (toggle && menu) {
        toggle.addEventListener('click', function () {
            var open = toggle.getAttribute('aria-expanded') !== 'true';
            toggle.setAttribute('aria-expanded', String(open));
            menu.classList.toggle('is-open', open);
        });
        root.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && menu.classList.contains('is-open')) {
                menu.classList.remove('is-open');
                toggle.setAttribute('aria-expanded', 'false');
                toggle.focus();
            }
        });
    }

    var form = root.querySelector('[data-dates]');
    if (!form) {
        return;
    }
    var start = form.elements.start_date;
    var end = form.elements.end_date;
    var error = form.querySelector('[data-date-error]');
    var now = new Date();
    var today = [now.getFullYear(), String(now.getMonth() + 1).padStart(2, '0'), String(now.getDate()).padStart(2, '0')].join('-');
    start.min = today;
    end.min = today;

    function look() {
        start.setCustomValidity('');
        end.setCustomValidity('');
        error.textContent = '';
        end.min = start.value || today;
        if (start.value && start.value < today) {
            start.setCustomValidity(form.dataset.wordPast || '');
        }
        if (start.value && end.value && end.value < start.value) {
            error.textContent = form.dataset.wordBackwards || '';
            end.setCustomValidity(error.textContent);
        }
    }

    [start, end].forEach(function (field) { field.addEventListener('change', look); });
    form.addEventListener('submit', function (event) {
        look();
        if (!form.checkValidity()) {
            event.preventDefault();
            form.reportValidity();
        }
    });
}());
