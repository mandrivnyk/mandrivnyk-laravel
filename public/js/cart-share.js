/*
 * P-604: «Скопіювати» beside the link that holds the cart.
 *
 * Plain JavaScript, no library, no build (ADR 0005, ADR 0033), and the smallest kind of improvement: the
 * link itself is printed by the server and can be read, selected and sent without this file at all. All
 * that is added here is one button, and even it falls back to selecting the text when the clipboard is
 * not given to the page (an insecure origin, a browser that refuses) - so the visitor is never left with
 * a button that silently does nothing.
 */
(function () {
    'use strict';

    var box = document.querySelector('[data-cart-share]');
    var field = box && box.querySelector('[data-cart-share-link]');
    if (!field) {
        return;
    }

    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'cart__share-copy';
    button.textContent = box.dataset.wordCopy || 'Copy';

    button.addEventListener('click', function () {
        field.select();
        var said = function () {
            button.textContent = box.dataset.wordCopied || 'Copied';
            setTimeout(function () { button.textContent = box.dataset.wordCopy || 'Copy'; }, 2000);
        };
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            navigator.clipboard.writeText(field.value).then(said, function () {});

            return;
        }
        // No clipboard: the text is selected, and the visitor's own copy does the rest.
    });

    field.parentNode.insertBefore(button, field.nextSibling);
}());
