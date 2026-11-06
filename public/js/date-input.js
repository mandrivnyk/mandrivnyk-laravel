/**
 * P-629 (the owner, 06.11): the native calendar of a date field opens from a press anywhere in the field,
 * not only from the small icon at its right edge. One delegated listener for the WHOLE storefront, because
 * the rule is the same in all three places the field appears - the finder of the home page, the calculator
 * of a product (P-340) and the cart - and a listener per place is a rule that rots in two of them.
 *
 * It used to live inside `public/js/calculator.js`, bound to that one form; the other two fields had no
 * such rule at all. `DateInputRuleTest` guards both ends of the contract: the component prints
 * `data-date-input`, and exactly one script in public/js opens the picker from a click on it.
 *
 * ONLY a press, and NOT the focus - a fork of the card, measured. The card asked for «click or focus», and
 * focus was tried first: Chrome counts the keydown of Tab as user activation, so `showPicker()` succeeded
 * and the native calendar swallowed every Tab after it. `ProductCardTest`, which walks the page with the
 * keyboard, pressed Tab 120 times and never reached the tabs. A press already opens the calendar from
 * anywhere in the field, which is what the owner asked to be able to do; opening it at the keyboard's
 * passage through the field takes the page away from the person who has no mouse.
 *
 * `showPicker()` can still refuse (an older browser, no activation), so the call is wrapped: its refusal
 * is the browser's rule, not a fault of ours, and the field is left alone.
 */
(function () {
    'use strict';

    function open(event) {
        var field = event.target;
        if (!field || !field.hasAttribute || !field.hasAttribute('data-date-input')) {
            return;
        }
        if (typeof field.showPicker !== 'function') {
            return;
        }
        try {
            field.showPicker();
        } catch (error) {
            // No user activation (a Tab into the field), or the browser refused: leave the field alone.
        }
    }

    document.addEventListener('click', open);

    /**
     * P-629 (the owner, 06.11): an empty field says its own name instead of the browser's format mask. Only
     * the browser knows whether a value is in there, so the state is marked here and drawn by the
     * stylesheet - `data-empty` on the wrapper. A page served without this script keeps the plain field it
     * had before, mask and all.
     */
    function mark(field) {
        var box = field.closest ? field.closest('[data-date-field]') : null;
        if (box) {
            box.toggleAttribute('data-empty', field.value === '');
        }
    }

    function markAll() {
        var fields = document.querySelectorAll('[data-date-field] input[data-date-input]');
        for (var i = 0; i < fields.length; i++) {
            mark(fields[i]);
        }
    }

    document.addEventListener('input', function (event) {
        if (event.target && event.target.hasAttribute && event.target.hasAttribute('data-date-input')) {
            mark(event.target);
        }
    });
    document.addEventListener('change', function (event) {
        if (event.target && event.target.hasAttribute && event.target.hasAttribute('data-date-input')) {
            mark(event.target);
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', markAll);
    } else {
        markAll();
    }
})();
