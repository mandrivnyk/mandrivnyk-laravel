/*
 * P-620: the script of the CATEGORY page in the SOLAR theme.
 *
 * It is the theme's own and NOT the home page's: solar-nav.js expects the home's date form and would stand
 * down here anyway, and the kit's README says the same - the category drives its menu itself. Both files do
 * the menu, and that is the whole of the duplication; everything else differs.
 *
 * Plain JavaScript, no library, no build (ADR 0005, ADR 0033). Every part guards on the element it needs,
 * because this page is built in three cards: the frame is P-620, the filter P-621, the products P-622, and
 * a file that threw on a missing node would take the whole page with it in between.
 *
 * `sn-js` is put on by this file and by nothing else: without it the stylesheet leaves the navigation open
 * and the disclosures as the server served them, which is the right failure.
 */
(function () {
    'use strict';

    var root = document.querySelector('.ct');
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

    // The FIRST state on a phone only. A later resize does not overwrite what the visitor has opened since:
    // a disclosure that reopens itself under the thumb is worse than one that stays where it was put.
    if (window.matchMedia('(max-width: 767px)').matches) {
        [].slice.call(root.querySelectorAll('.ct-catalog, .ct-filter')).forEach(function (box) { box.open = false; });
    }

    // The price table is NOT here, and that is deliberate: ours folds by markup alone (P-307), and
    // `RentalPriceTableTest` holds that nothing scripted touches it. The kit's unfold button is not taken.

    // P-621: «from» greater than «to» is said early and politely. What BINDS is the server, which checks the
    // same thing again (P-460); a check in the browser is a courtesy, and its words come from the markup
    // because this file writes no Ukrainian of its own (ADR 0005).
    //
    // And it does NOT hold the form back. P-460 proved that a range with nothing inside it answers «за
    // вибраними параметрами нічого не знайдено» with a way back, and that answer is the server's and true;
    // a browser check that cancelled the submit would replace a true answer with a dialogue, and the page
    // would stop telling the visitor anything at all when the script failed to load. So the note appears and
    // the form still goes.
    var form = root.querySelector('[data-filter-form]');
    var error = form && form.querySelector('[data-filter-error]');
    if (form && error) {
        var ranges = [].slice.call(form.querySelectorAll('.filter-range'));
        var look = function () {
            var said = '';
            ranges.forEach(function (range) {
                var fields = range.querySelectorAll('input');
                var from = fields[0];
                var to = fields[1];
                if (!from || !to) {
                    return;
                }
                var a = parseFloat(String(from.value).replace(',', '.'));
                var b = parseFloat(String(to.value).replace(',', '.'));
                if (!isNaN(a) && !isNaN(b) && a > b) {
                    said = error.dataset.word || '';
                }
            });
            error.textContent = said;
        };
        ranges.forEach(function (range) {
            [].slice.call(range.querySelectorAll('input')).forEach(function (field) { field.addEventListener('input', look); });
        });
        form.addEventListener('submit', look);
    }

}());
