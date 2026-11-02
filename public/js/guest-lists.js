/*
 * P-590/591/592: the three lists a visitor keeps in his own browser - what he looked at, what he marked, what he
 * compares. Plain JavaScript, no library, no build (ADR 0005, ADR 0033).
 *
 * The cookie is legacy's, name for name and shape for shape (supreme.shop.js `pSetList`): `shop_viewed`,
 * `shop_favorites`, `shop_compare`, a comma-separated list of ids, NEWEST FIRST, path `/`, thirty days, cut at a
 * hundred. The server reads the same thing ({@see App\Modules\Sites\Support\GuestLists}) and draws the pages; this
 * file is the only thing that WRITES it, and the two are kept together by `GuestListTest`, which writes a cookie the
 * way this file does and asks the page what it sees.
 *
 * Nothing here knows what a product is called or what it costs: a list is ids. The pages are the server's.
 */
(function () {
    'use strict';

    // Legacy's own numbers, and the server's (GuestLists::LIMIT, ::DAYS).
    var LIMIT = 100;
    var DAYS = 30;
    var COOKIES = { favourites: 'shop_favorites', compare: 'shop_compare', viewed: 'shop_viewed' };

    function read(list) {
        var name = COOKIES[list];
        if (!name) {
            return [];
        }
        var found = document.cookie.split('; ').find(function (pair) {
            return pair.indexOf(name + '=') === 0;
        });
        if (!found) {
            return [];
        }

        return found.slice(name.length + 1).split(',')
            .map(function (id) { return id.trim(); })
            .filter(function (id, at, all) { return /^[1-9][0-9]{0,9}$/.test(id) && all.indexOf(id) === at; })
            .slice(0, LIMIT);
    }

    function write(list, ids) {
        var name = COOKIES[list];
        if (!name) {
            return;
        }
        if (!ids.length) {
            // An empty list leaves no cookie at all, as legacy's `removeCookie` does: a visitor who emptied a list
            // carries nothing of it afterwards.
            document.cookie = name + '=; path=/; max-age=0; SameSite=Lax';

            return;
        }
        document.cookie = name + '=' + ids.slice(0, LIMIT).join(',') + '; path=/; max-age=' + (DAYS * 24 * 60 * 60) + '; SameSite=Lax';
    }

    function tell(list, ids) {
        if (window.storefrontBar) {
            window.storefrontBar.setCount(list, ids.length);
        }
    }

    var lists = {
        ids: function (list) {
            return read(list);
        },
        has: function (list, id) {
            return read(list).indexOf(String(id)) !== -1;
        },
        /** Newest first, each id once - so looking at a thing again moves it to the front, as legacy does. */
        add: function (list, id) {
            var ids = read(list).filter(function (kept) { return kept !== String(id); });
            ids.unshift(String(id));
            write(list, ids);
            tell(list, ids);

            return ids;
        },
        remove: function (list, id) {
            var ids = read(list).filter(function (kept) { return kept !== String(id); });
            write(list, ids);
            tell(list, ids);

            return ids;
        },
        toggle: function (list, id) {
            return lists.has(list, id) ? (lists.remove(list, id), false) : (lists.add(list, id), true);
        },
        count: function (list) {
            return read(list).length;
        },
    };

    window.storefrontLists = lists;

    /* ---- the product page writes «Переглянуті» ---- */

    var heading = document.querySelector('h1[data-product]');
    if (heading) {
        lists.add('viewed', heading.getAttribute('data-product'));
    }

    /* ---- the buttons that put a thing on a list and take it off (P-591/592) ---- */

    function paint(button, on) {
        button.classList.toggle('is-active', on);
        button.setAttribute('aria-pressed', on ? 'true' : 'false');
    }

    [].forEach.call(document.querySelectorAll('[data-list-toggle]'), function (button) {
        // Printed `hidden`: the cookie can only be written here, so a page without this file shows no button that
        // could not work. The state it arrives in is the server's reading of the same cookie - nothing to correct.
        button.hidden = false;
        button.addEventListener('click', function () {
            var list = button.getAttribute('data-list-toggle');
            var id = button.getAttribute('data-product');
            var on = lists.toggle(list, id);

            // Every button about the same product on this page, not only the one pressed: a listing can show the
            // same thing twice (the related block under a product), and two buttons of one list disagreeing is
            // the sort of thing nobody reports and everybody notices.
            [].forEach.call(document.querySelectorAll('[data-list-toggle="' + list + '"][data-product="' + id + '"]'), function (same) {
                paint(same, on);
            });
            if (window.storefrontBar) {
                window.storefrontBar.highlight(list);
            }
        });
    });

    /* ---- a list page takes a thing off ---- */

    // The buttons are printed `hidden`: without this file there is nothing to press, because the cookie can only be
    // written here. Shown now, and only now.
    [].forEach.call(document.querySelectorAll('[data-list-remove]'), function (button) {
        button.hidden = false;
        button.addEventListener('click', function () {
            var list = button.getAttribute('data-list-remove');
            var id = button.getAttribute('data-product');
            lists.remove(list, id);

            var card = button.closest('[data-list-item]');
            if (card) {
                card.remove();
            }
            if (window.storefrontBar) {
                window.storefrontBar.highlight(list);
            }
            // The last one taken off leaves a list that is empty, and an empty list is a different page (it says
            // so, and offers the way on). The server writes that page; asking for it again is the honest way to
            // get it, and it happens once.
            if (!document.querySelector('[data-list-item]')) {
                window.location.reload();
            }
        });
    });
}());
