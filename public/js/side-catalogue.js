/*
 * P-598: on a phone the catalogue is an accordion of folded roots, as the live site has it.
 *
 * Plain JavaScript, no library, no build (ADR 0005, ADR 0033), and it does ONE thing: on a narrow screen it closes
 * the root the SERVER opened. That root is open by design (P-451: the branch the visitor stands in is open, and his
 * page says so), which is right beside the content on a wide screen and wrong under it on a phone - there the
 * fifteen sub-sections of «Прокат туристичного спорядження» are the whole first screen of the catalogue block.
 *
 * Why a script at all, when everything else here is markup: `open` is an ATTRIBUTE, and no stylesheet can take it
 * off. The width is asked with the SAME media query the layout uses for the side column (min-width: 900px), so
 * there is no second number to keep in step with the first. Without this file the page is exactly as it was: the
 * branch is open on every width, which is the state the server serves and nothing is broken by it.
 *
 * The visitor's own taps are never undone: what is remembered is only what the server sent, and it is restored
 * when the window grows wide again.
 */
(function () {
    'use strict';

    var side = document.querySelector('.side__catalogue');
    if (!side || !window.matchMedia) {
        return;
    }

    var roots = [].slice.call(side.querySelectorAll(':scope > ul > li > details'));
    if (roots.length === 0) {
        return;
    }

    // What the server said, before anybody touched anything: the only state this file is allowed to restore.
    roots.forEach(function (root) {
        root.dataset.sideServerOpen = root.open ? '1' : '0';
    });

    var wide = window.matchMedia('(min-width: 900px)');

    function apply() {
        roots.forEach(function (root) {
            if (!wide.matches) {
                // A phone: folded rows, every one of them. A tap opens the one that was tapped - that is the
                // browser's own doing, and this file does not interfere with it again.
                root.open = false;

                return;
            }
            if (root.dataset.sideServerOpen === '1') {
                root.open = true;
            }
        });
    }

    apply();
    // `change` and not `resize`: it fires when the answer CHANGES, which is the only moment there is anything to do.
    if (typeof wide.addEventListener === 'function') {
        wide.addEventListener('change', apply);
    }
}());
