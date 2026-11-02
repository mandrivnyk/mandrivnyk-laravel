/*
 * P-598: on a phone the catalogue is the accordion the live site has - the «Каталог» button, green rows, one root
 * open at a time.
 *
 * Plain JavaScript, no library, no build (ADR 0005, ADR 0033), and it does only what a stylesheet CANNOT do, which
 * is set and unset attributes:
 *
 *   1. `hidden` on the «Каталог» button, so that it exists only where it works. The page is served with the button
 *      hidden and the sections open under their title - exactly what it was before this file - and a browser that
 *      never ran the script keeps that catalogue instead of a dead control.
 *   2. `hidden` on the lists, which is what the button does: on a phone the sections start hidden behind it, as
 *      production starts them (`.menubar .menu_wrapper { display: none }` under 767 px, shown by `.open`).
 *   3. `open` on the roots: the branch the visitor stands in is opened by the SERVER (P-451), which is right beside
 *      the content and wrong under it on a phone - there the fifteen sub-sections of «Прокат туристичного
 *      спорядження» are the whole first screen of the block. And one root at a time: opening the second folds the
 *      first, which is what the owner asked for after the first pass of this card.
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
        lists.forEach(function (list) {
            list.hidden = !open;
        });
        if (fold) {
            fold.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
    }

    function apply() {
        if (fold) {
            fold.hidden = wide.matches;
        }
        // The class says the button is live, and the sheet swaps the yellow title for it. Nothing else hangs on it:
        // the green rows of the phone are the media query's own doing, so a page without this script still looks
        // like the live site - it is only unfoldable.
        side.classList.toggle('side__catalogue--phone', !wide.matches);
        // Behind the button on a phone, as production has it; beside the content it is a column and nothing hides.
        show(wide.matches);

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
            show(fold.getAttribute('aria-expanded') !== 'true');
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
