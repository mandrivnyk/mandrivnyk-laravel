/*
 * P-598: on a phone the catalogue is the accordion the live site has - the «Каталог» button, green rows, one root
 * open at a time.
 *
 * Plain JavaScript, no library, no build (ADR 0005, ADR 0033). Third pass (02.11): HIDING IS THE SHEET'S WORK, not
 * this file's. It used to set `hidden` on the button and on the lists, and because it is `defer` the page drew the
 * whole open catalogue first and folded it away after - the flash the owner kept seeing on a fresh load. The sheet
 * now hides the sections under 900 px from the first frame, as production does it, and what is left here is only
 * what no sheet can do:
 *
 *   1. the CLASS the button's state hangs on (`side__catalogue--open`), and `aria-expanded` with it;
 *   2. `open` on the roots: the branch the visitor stands in is opened by the SERVER (P-451), which is right beside
 *      the content and wrong under it on a phone - there the fifteen sub-sections of «Прокат туристичного
 *      спорядження» are the whole first screen of the block. And one root at a time: opening the second folds the
 *      first, which is what the owner asked for after the first pass of this card.
 *
 * A page without this file is answered by the partial's own `<noscript>`: the sections open under their title, no
 * dead button. Nothing here needs to run before the first paint, which is the whole point of the change.
 *
 * The width is asked with the SAME media query the layout uses for the side column (min-width: 900px), so there is
 * no second number to keep in step with the first. The visitor's own taps are never undone: what is remembered is
 * only what the server sent, and it is restored when the window grows wide again.
 */
(function () {
    'use strict';

    var side = document.querySelector('.side__catalogue');
    if (!side || !window.matchMedia) {
        return;
    }

    var fold = side.querySelector(':scope > .side__fold');
    var lists = [].slice.call(side.querySelectorAll(':scope > ul'));
    var roots = [].slice.call(side.querySelectorAll(':scope > ul > li > details'));
    if (lists.length === 0) {
        return;
    }

    // What the server said, before anybody touched anything: the only state this file is allowed to restore.
    roots.forEach(function (root) {
        root.dataset.sideServerOpen = root.open ? '1' : '0';
    });

    var wide = window.matchMedia('(min-width: 900px)');

    function show(open) {
        // One class, and the sheet does the rest - under 900 px it shows the lists, above it the rule does not
        // apply at all and the column stands as it always did.
        side.classList.toggle('side__catalogue--open', open);
        if (fold) {
            fold.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
    }

    function apply() {
        // Folded again whenever the width changes: the phone's first state is folded, and coming back from a wide
        // screen must not leave the sections open behind a button that says they are not.
        show(false);

        roots.forEach(function (root) {
            if (!wide.matches) {
                // A phone: folded rows, every one of them. A tap opens the one that was tapped - that is the
                // browser's own doing, and this file only sees to it that the others close.
                root.open = false;

                return;
            }
            if (root.dataset.sideServerOpen === '1') {
                root.open = true;
            }
        });
    }

    if (fold) {
        fold.addEventListener('click', function () {
            show(!side.classList.contains('side__catalogue--open'));
        });
    }

    // One root at a time, on a phone. `toggle` does not bubble, so every root carries its own listener; and only the
    // ROOTS are exclusive - a sub-section keeps whatever its own branch had open.
    roots.forEach(function (root) {
        root.addEventListener('toggle', function () {
            if (wide.matches || !root.open) {
                return;
            }
            roots.forEach(function (other) {
                if (other !== root) {
                    other.open = false;
                }
            });
        });
    });

    apply();
    // `change` and not `resize`: it fires when the answer CHANGES, which is the only moment there is anything to do.
    if (typeof wide.addEventListener === 'function') {
        wide.addEventListener('change', apply);
    }
}());
