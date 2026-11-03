/*
 * P-604 / P-615: sending the cart on - the system's own share sheet where there is one, the link and a
 * button that really copies where there is not.
 *
 * Plain JavaScript, no library, no build (ADR 0005, ADR 0033), and the smallest kind of improvement: the
 * link itself is printed by the server and can be read, selected and sent without this file at all.
 *
 * Two things were wrong after P-604, and the owner found both on 03.11.
 *
 * ONE: there was nowhere to send it to - only a link to copy by hand. A phone already knows every
 * application the visitor has, and `navigator.share` is how a page asks for that list. So where the
 * browser has it, the button opens the sheet; where it has not (a desktop, an older browser), the field
 * and «Скопіювати» stay exactly as they were. The sheet is asked for the LINK the server printed and
 * nothing else - no name, no basket contents beyond what P-604 already put in the address.
 *
 * TWO: «Скопіювати» did not copy. `navigator.clipboard` is given only to a SECURE context, and the dev
 * site is plain http, so the page fell through to `field.select()` - which highlights the text and leaves
 * the visitor to press the keys themselves. That is not what a button labelled «Скопіювати» promises.
 * `document.execCommand('copy')` is deprecated and still works everywhere, including over http, and it is
 * the only thing that does; so it is the fallback, and the button says «Скопійовано» only when a copy
 * actually reported success.
 */
(function () {
    'use strict';

    var box = document.querySelector('[data-cart-share]');
    var field = box && box.querySelector('[data-cart-share-link]');
    if (!field) {
        return;
    }

    var canShare = typeof navigator.share === 'function';

    function flash(node, word) {
        var was = node.textContent;
        node.textContent = word;
        setTimeout(function () { node.textContent = was; }, 2000);
    }

    /** True when the text really reached the clipboard. */
    function copied() {
        field.select();
        field.setSelectionRange(0, field.value.length);
        try {
            if (document.execCommand('copy')) {
                return true;
            }
        } catch (e) {
            // An older browser, or one that refuses: the text is selected, which is where we were before.
        }

        return false;
    }

    var copy = document.createElement('button');
    copy.type = 'button';
    copy.className = 'cart__share-copy';
    copy.textContent = box.dataset.wordCopy || 'Copy';
    copy.addEventListener('click', function () {
        var said = function () { flash(copy, box.dataset.wordCopied || 'Copied'); };
        // The modern way first, because it does not need the field to be selected and leaves no selection
        // behind; `execCommand` only when it is missing (plain http) or says no.
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            navigator.clipboard.writeText(field.value).then(said, function () {
                if (copied()) {
                    said();
                }
            });

            return;
        }
        if (copied()) {
            said();
        }
    });
    field.parentNode.insertBefore(copy, field.nextSibling);

    if (!canShare) {
        return;
    }

    // P-615: the sheet. It stands BEFORE the hint and the field, because where it exists it is the answer
    // and the link is the long way round; the link is left on the page all the same, for the visitor who
    // would rather paste it somewhere this sheet does not list.
    var share = document.createElement('button');
    share.type = 'button';
    share.className = 'cart__share-now';
    share.textContent = box.dataset.wordShare || box.querySelector('summary').textContent.trim();
    share.addEventListener('click', function () {
        navigator.share({
            title: box.dataset.wordTitle || document.title,
            url: field.value,
        }).catch(function () {
            // The visitor closed the sheet, or the browser refused: nothing to say, the link is still here.
        });
    });
    box.insertBefore(share, box.querySelector('summary').nextSibling);
}());
