/*
 * P-446: the product photo gallery. Plain JavaScript, no library, no build (ADR 0033).
 *
 * The page prints every photo once, as a link to its large file inside <ul data-gallery>. The first <li> is the
 * big one (class is-active), the others are thumbnails. Without this script a click follows the link to the large
 * file. With it: a click on a thumbnail makes that photo the big one; a click on the big photo opens it in a
 * lightbox (Esc, the backdrop or the close button shut it; the arrows and the side buttons step through the photos).
 * The `sizes` of each picture follows its place, so a thumbnail does not fetch the large file.
 * The lightbox is built here, not printed, so a page without the script carries no dead markup.
 */
(function () {
    'use strict';

    var gallery = document.querySelector('[data-gallery]');
    if (!gallery) {
        return;
    }

    var items = [].slice.call(gallery.querySelectorAll('li'));
    var sizesMain = gallery.getAttribute('data-sizes-main');
    var sizesThumb = gallery.getAttribute('data-sizes-thumb');
    var current = 0;
    var box = null;
    var boxImage = null;
    var boxButtons = null;
    var opened = -1;

    items.forEach(function (item, index) {
        if (item.classList.contains('is-active')) {
            current = index;
        }
    });

    function setSizes(item, value) {
        [].forEach.call(item.querySelectorAll('source, img'), function (element) {
            element.setAttribute('sizes', value);
        });
    }

    function show(index) {
        current = index;
        items.forEach(function (item, i) {
            var active = i === index;
            item.classList.toggle('is-active', active);
            item.querySelector('a').setAttribute('aria-current', active ? 'true' : 'false');
            setSizes(item, active ? sizesMain : sizesThumb);
        });
    }

    function button(className, label, text) {
        var element = document.createElement('button');
        element.type = 'button';
        element.className = className;
        element.setAttribute('aria-label', label);
        element.textContent = text;
        return element;
    }

    function build() {
        box = document.createElement('div');
        box.className = 'gallery-lightbox';
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-modal', 'true');
        box.hidden = true;
        boxImage = document.createElement('img');
        boxImage.alt = '';
        var close = button('gallery-lightbox__close', gallery.getAttribute('data-close'), '×');
        var prev = button('gallery-lightbox__prev', gallery.getAttribute('data-prev'), '‹');
        var next = button('gallery-lightbox__next', gallery.getAttribute('data-next'), '›');
        boxButtons = [prev, next];
        box.appendChild(boxImage);
        box.appendChild(close);
        box.appendChild(prev);
        box.appendChild(next);
        document.body.appendChild(box);

        close.addEventListener('click', closeBox);
        prev.addEventListener('click', function () { step(-1); });
        next.addEventListener('click', function () { step(1); });
        box.addEventListener('click', function (event) {
            if (event.target === box) {
                closeBox();
            }
        });
    }

    function load(index) {
        opened = index;
        var link = items[index].querySelector('a');
        boxImage.src = link.getAttribute('href');
        boxImage.alt = items[index].querySelector('img').alt;
    }

    function step(direction) {
        var index = (opened + direction + items.length) % items.length;
        load(index);
        show(index);
    }

    function openBox(index) {
        if (box === null) {
            build();
        }
        boxButtons.forEach(function (element) {
            element.hidden = items.length < 2;
        });
        load(index);
        box.hidden = false;
        document.documentElement.classList.add('gallery-lock');
        box.querySelector('.gallery-lightbox__close').focus();
    }

    function closeBox() {
        box.hidden = true;
        document.documentElement.classList.remove('gallery-lock');
        var link = items[opened].querySelector('a');
        opened = -1;
        link.focus();
    }

    gallery.addEventListener('click', function (event) {
        var link = event.target.closest ? event.target.closest('a') : null;
        if (!link || !gallery.contains(link)) {
            return;
        }
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.button === 1) {
            return;
        }
        event.preventDefault();
        var index = items.indexOf(link.parentNode);
        if (index === current) {
            openBox(index);
        } else {
            show(index);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (opened < 0) {
            return;
        }
        if (event.key === 'Escape') {
            closeBox();
        } else if (event.key === 'ArrowLeft') {
            step(-1);
        } else if (event.key === 'ArrowRight') {
            step(1);
        }
    });
}());
