/*
 * P-560: after "Show" the category filter brings the visitor to the result. Plain JavaScript, no library, no build (ADR 0033).
 *
 * The server already does the first half: a narrowed list arrives with the filter CLOSED (the "picked N" badge stays in its summary).
 * Without this script the browser stands at the top of the page, which is worse but works. With it the page scrolls so that the
 * filter's bar and the head of the list are in the frame. The address is not touched: no #fragment, no parameter.
 * A back/forward step or a reload is left to the browser's own scroll restoration.
 */
(function () {
    'use strict';

    var filter = document.querySelector('details.filter[data-filter-applied]');
    if (!filter) {
        return;
    }

    var entry = window.performance && performance.getEntriesByType ? performance.getEntriesByType('navigation')[0] : null;
    if (entry && (entry.type === 'back_forward' || entry.type === 'reload')) {
        return;
    }

    filter.scrollIntoView({ block: 'start' });
})();
