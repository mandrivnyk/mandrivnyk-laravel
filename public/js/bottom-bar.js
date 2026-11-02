/*
 * P-589: the sticky bottom bar of the storefront. Plain JavaScript, no library, no build (ADR 0005, ADR 0033).
 *
 * The bar itself needs no script: the server prints the four counts and the cart's sum, and without this file they
 * stand exactly as the page was served. What this file adds is the ONE way to change them from elsewhere - the
 * guest lists (P-590/591/592) and adding to the cart (P-593) all come through here, so there is one place that
 * knows where a count lives and how long the flash lasts.
 *
 * Legacy's own `ftHighlight` (supreme.shop.js) is the model, numbers and all: the cell keeps the flash 2200 ms
 * for the cart and 1000 ms for the others, because the cart is the one the visitor has to find after a flight.
 */
(function () {
    'use strict';

    var bar = document.querySelector('[data-bottom-bar]');
    if (!bar) {
        return;
    }

    // Legacy's two durations, in milliseconds (supreme.shop.js: `target.is('#ft_cart') ? 2200 : 1000`).
    var CART_FLASH = 2200;
    var LIST_FLASH = 1000;

    var timers = {};

    function node(name) {
        return bar.querySelector('[data-bar-node="' + name + '"]');
    }

    /** The cell flashes, as legacy's `.added` does. Called again while it is lit, it starts the time over. */
    function highlight(name) {
        var cell = node(name);
        if (!cell) {
            return;
        }
        cell.classList.add('is-added');
        clearTimeout(timers[name]);
        timers[name] = setTimeout(function () {
            cell.classList.remove('is-added');
        }, name === 'cart' ? CART_FLASH : LIST_FLASH);
    }

    /*
     * The number in a cell. The cell also carries the word a screen reader hears ("3 у списку"), so the label moves
     * with the number: a bare digit read out of its cell says nothing, and a label left behind would say something
     * false - which is worse.
     */
    function setCount(name, many) {
        var cell = node(name);
        var count = cell && cell.querySelector('[data-bar-count]');
        if (!count) {
            return;
        }
        count.textContent = String(many);
        var template = bar.getAttribute(name === 'cart' ? 'data-bar-cart-label' : 'data-bar-count-label');
        if (template) {
            count.setAttribute('aria-label', template.replace('%s', String(many)));
        }
    }

    /** What the cart cell says after a line went in: the two numbers CartSummary gave the answer (P-593). */
    function cart(many, sum) {
        setCount('cart', many);
        var cell = node('cart');
        var total = cell && cell.querySelector('[data-bar-sum]');
        if (total) {
            total.textContent = typeof sum === 'string' ? sum : '';
        }
    }

    window.storefrontBar = {
        node: node,
        highlight: highlight,
        setCount: setCount,
        cart: cart,
    };
}());
