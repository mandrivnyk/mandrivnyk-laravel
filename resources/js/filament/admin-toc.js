/*
 * P-502: a table of contents for the long pages of the "Проєкт" group, built from the headings that
 * are actually on the page.
 *
 * Why it is built here and not written beside the page: half of the Розробка screen lives inside an
 * `@else` - open a card and those sections do not exist at all - and the instruction page draws its
 * headings from a document that changes without anyone touching the template. A list written beside
 * them would be right today and quietly wrong tomorrow, which is the failure this project keeps
 * finding (REPORT.md said 64 cards with 418 on disk). The headings are the one source, so the
 * contents are read FROM them.
 *
 * No library and no build step (ADR 0019, ADR 0033): one file, published by `filament:assets`.
 * It writes nothing, reads no network and touches no state - it only adds an id where a heading has
 * none, so a link has somewhere to point.
 */
(function () {
    'use strict';

    var SELECTOR = '[data-toc] h2';

    function slug(text, used) {
        var base = text.toLowerCase().replace(/[^\wа-яїієґё\s-]+/gi, '').trim().replace(/\s+/g, '-');
        if (!base) {
            base = 'rozdil';
        }
        var id = base;
        var n = 2;
        while (used[id]) {
            id = base + '-' + n++;
        }
        used[id] = true;

        return id;
    }

    function build() {
        var root = document.querySelector('[data-toc]');
        if (!root) {
            return;
        }

        var old = document.querySelector('.adm-toc');
        if (old) {
            old.remove();
        }

        var headings = Array.prototype.slice.call(document.querySelectorAll(SELECTOR));
        // one heading is a page, not a contents: the nav would say nothing the eye does not already see
        if (headings.length < 2) {
            return;
        }

        var used = {};
        var nav = document.createElement('nav');
        nav.className = 'adm-toc';
        nav.setAttribute('aria-label', 'Зміст сторінки');

        var title = document.createElement('p');
        title.className = 'adm-toc-title';
        title.textContent = 'На сторінці';
        nav.appendChild(title);

        var list = document.createElement('ol');
        list.className = 'adm-toc-list';

        headings.forEach(function (h) {
            var text = (h.textContent || '').replace(/\s+/g, ' ').trim();
            if (!text) {
                return;
            }
            if (!h.id) {
                h.id = slug(text, used);
            }
            var li = document.createElement('li');
            var a = document.createElement('a');
            a.href = '#' + h.id;
            a.textContent = text;
            a.setAttribute('data-toc-link', h.id);
            li.appendChild(a);
            list.appendChild(li);
        });

        nav.appendChild(list);
        document.body.appendChild(nav);
        mark(headings, nav);
    }

    /* which section the reader is in: the last heading above the top of the screen */
    function mark(headings, nav) {
        var current = null;
        var tick = function () {
            var seen = null;
            headings.forEach(function (h) {
                if (h.getBoundingClientRect().top <= 80) {
                    seen = h.id;
                }
            });
            if (seen === current) {
                return;
            }
            current = seen;
            Array.prototype.forEach.call(nav.querySelectorAll('[data-toc-link]'), function (a) {
                a.classList.toggle('adm-toc-here', a.getAttribute('data-toc-link') === current);
            });
        };
        tick();
        window.addEventListener('scroll', function () {
            window.requestAnimationFrame(tick);
        }, { passive: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', build);
    } else {
        build();
    }

    /* Livewire redraws the page in place (open a card on Розробка and the sections change): rebuild. */
    document.addEventListener('livewire:navigated', build);
    document.addEventListener('livewire:update', build);
})();
