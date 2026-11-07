/*
 * P-629: the two things the v3 home needs a script for - the menu of a phone, and the dates a visitor must
 * not be allowed to send back to front. The same two as P-619's `solar-nav.js`, against the v3 frame.
 *
 * Plain JavaScript, no library, no build (ADR 0005, ADR 0033), and an improvement over something that works
 * without it: the navigation is SERVED open, and the class that lets the stylesheet fold it (`solar-js`) is
 * put on here. A browser that never runs this keeps every link on the screen, which is the right failure.
 * The FAQ is `details`/`summary` and needs no script at all.
 *
 * What the kit's own `home.js` does and this does NOT: a localStorage «favourite» and a toast. Ours is the
 * storefront's own button (P-591/P-599), which asks the server and is drawn right on the first paint.
 *
 * The dates are checked HERE only to say so early and politely. What binds is the server (P-307, P-508);
 * the words come from the markup, because uk/ru live in lang/.
 */
(function () {
    'use strict';

    // P-630: on the home the whole body wears the theme; on the category, the product and the cart only the
    // chrome does, in a wrapper of its own. The class that lets the stylesheet fold the menu goes on
    // whichever of the two is there, and the rest of this file looks inside the document either way.
    var root = document.querySelector('body.solar') || document.querySelector('.v3-chrome');
    if (!root) {
        return;
    }
    (document.querySelector('body.solar') || root).classList.add('solar-js');

    var toggle = document.querySelector('[data-menu-toggle]');
    var menu = document.querySelector('#v3-nav');
    if (toggle && menu) {
        var close = function () {
            menu.classList.remove('is-open');
            toggle.setAttribute('aria-expanded', 'false');
        };
        toggle.addEventListener('click', function () {
            var open = toggle.getAttribute('aria-expanded') !== 'true';
            toggle.setAttribute('aria-expanded', String(open));
            menu.classList.toggle('is-open', open);
        });
        root.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && menu.classList.contains('is-open')) {
                close();
                toggle.focus();
            }
        });
        root.addEventListener('click', function (event) {
            if (menu.classList.contains('is-open') && !event.target.closest('.navigation')) {
                close();
            }
        });
    }

    var form = document.querySelector('[data-dates]');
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

/**
 * P-633 (the owner's design of 07.11): the catalogue menu of the header.
 *
 * The opening itself is the browser's: every panel is the body of a `<details>`, so a press and the
 * keyboard work with no script at all, and the stylesheet adds the pointer. What is left for a script is
 * only what markup cannot say - that ONE panel is open at a time, that Escape closes the open one and
 * gives the focus back to the sign that opened it, and that a press anywhere else closes it too.
 *
 * A page served without this file keeps a menu that opens and closes; it merely keeps two panels open at
 * once if somebody presses two signs.
 */
(function () {
    'use strict';

    var drops = [].slice.call(document.querySelectorAll('[data-nav-drop]'));
    if (drops.length === 0) {
        return;
    }

    function close(except) {
        drops.forEach(function (drop) {
            if (drop !== except) {
                drop.removeAttribute('data-pinned');
                drop.open = false;
            }
        });
    }

    drops.forEach(function (drop) {
        // `toggle` fires after the browser has opened it, which is exactly when the others must go.
        drop.addEventListener('toggle', function () {
            if (drop.open) {
                close(drop);
            }
            var summary = drop.querySelector('summary');
            if (summary) {
                summary.setAttribute('aria-expanded', drop.open ? 'true' : 'false');
            }
        });
        var summary = drop.querySelector('summary');
        if (summary) {
            summary.setAttribute('aria-expanded', 'false');
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }
        var open = drops.filter(function (drop) { return drop.open; })[0];
        if (!open) {
            return;
        }
        open.removeAttribute('data-pinned');
        open.open = false;
        var summary = open.querySelector('summary');
        if (summary) {
            summary.focus();
        }
    });

    // The pointer. A press and the keyboard open these panels without any of this - they are `<details>` -
    // but hovering cannot be done in the stylesheet: Chrome hides the body of a closed one with
    // `content-visibility`, which an author rule on the panel does not undo. Only where there IS a pointer
    // and room for a panel: on a phone the navigation is folded behind its button and opening on a stray
    // touch would be a trap.
    var pointer = window.matchMedia('(min-width: 901px) and (hover: hover)');
    drops.forEach(function (drop) {
        // P-633 (the owner, 07.11, round three): the pointer answers to the WHOLE trigger, not to the
        // little sign. For a section that is `.nav-branch` - the name, the sign and the panel under them -
        // so resting on the NAME opens it, and walking from the name down into the panel never leaves the
        // element that holds the menu open. Hung on the sign alone, as it was, the name did nothing and
        // the walk down crossed bare page: `pointerleave` fired and the menu shut before the pointer
        // arrived. «Каталог» and «Ще» are their own trigger and keep it.
        var zone = drop.closest('.nav-branch') || drop;
        var leaving = null;

        zone.addEventListener('pointerenter', function () {
            window.clearTimeout(leaving);
            if (pointer.matches && !drop.hasAttribute('data-pinned')) {
                drop.open = true;
            }
        });
        zone.addEventListener('pointerleave', function () {
            window.clearTimeout(leaving);
            if (!pointer.matches || drop.hasAttribute('data-pinned')) {
                return;
            }
            // A short grace, cancelled by coming back: a pointer crossing a border is not a decision to
            // close, and a menu that vanishes under the hand cannot be used at all.
            leaving = window.setTimeout(function () {
                if (!drop.hasAttribute('data-pinned')) {
                    drop.open = false;
                }
            }, 200);
        });

        // A PRESS on a pointer device PINS the panel instead of toggling it. Without this the two rules
        // fight: moving the mouse to the sign opens the panel, and the press that follows - the browser's
        // own toggle - shuts it again, so a click would read as doing nothing. Pinned, it stays until it is
        // pressed again, Escape, or a press elsewhere. `event.detail` is 0 for the click the KEYBOARD
        // sends, and there the browser's own toggle is exactly right, so it is left alone.
        var summary = drop.querySelector('summary');
        if (summary) {
            summary.addEventListener('click', function (event) {
                if (!pointer.matches || event.detail === 0) {
                    return;
                }
                event.preventDefault();
                if (drop.hasAttribute('data-pinned')) {
                    drop.removeAttribute('data-pinned');
                    drop.open = false;

                    return;
                }
                drop.setAttribute('data-pinned', '');
                drop.open = true;
                close(drop);
            });
        }
    });

    document.addEventListener('pointerdown', function (event) {
        var inside = drops.some(function (drop) { return drop.contains(event.target); });
        if (!inside) {
            close(null);
        }
    });
}());
